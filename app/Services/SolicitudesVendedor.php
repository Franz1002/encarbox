<?php

namespace App\Services;

use App\Filament\Resources\SolicitudVendedorResource;
use App\Models\Bitacora;
use App\Models\SolicitudVendedor;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Vendedor;
use App\Services\Avisos\AvisosPanel;
use App\Support\Permisos;
use App\Support\Telefono;
use Illuminate\Support\Str;
use Throwable;

/**
 * Las solicitudes para ser vendedor desde encarbox.org/vendedores (27 de noviembre, a pedido de Franz). Lo que eligió,
 * con la opción recomendada: quien vende se anota con su nombre, el de su tienda, su celular de WhatsApp, qué vende, el
 * enlace de su página en redes y su zona; no recibe enlace todavía. Le llega al personal a la campana y a Vendedores →
 * Solicitudes; alguien le escribe o lo llama a ese celular, mira su página y la aprueba (se crea el vendedor, con su
 * enlace, y se le envía como siempre) o la rechaza. Sin foto del carnet: guardar carnets es delicado y sin SEGIP no se
 * puede comprobar; el carnet se le mira en persona la primera vez que trae paquetes.
 */
final class SolicitudesVendedor
{
    /** El tipo de su aviso en la campana (App\Services\Avisos\AvisosPanel). */
    public const AVISO = 'solicitud_vendedor';

    /** Las rechazadas se borran a los tantos días: tienen datos de una persona que no trabaja con nosotros. */
    public const DIAS_RECHAZADAS = 30;

    /** Como mucho, tantas sin revisar: más que eso no es gente de verdad, y el formulario lo dice. */
    public const MAXIMO_PENDIENTES = 100;

    /** Las que se pueden aprobar o rechazar: la que falta revisar y la que espera que abra una sucursal. */
    public const SIN_REVISAR = ['pendiente', 'en_espera'];

    /** Como mucho, tantas esperando una sucursal. Aparte de las otras: no les quitan lugar. */
    public const MAXIMO_EN_ESPERA = 300;

    /** Quien esperaba y nadie revisó se borra al año (lo dice la política de privacidad). */
    public const DIAS_EN_ESPERA = 365;

    /** Las páginas de redes que se aceptan como «su página»: así el personal no abre un enlace a cualquier sitio. */
    public const REDES = ['facebook.com', 'fb.com', 'fb.me', 'instagram.com', 'tiktok.com'];

    /**
     * Las reglas del formulario del sitio, con sus mensajes de "tú" (la página de vendedores le habla de tú).
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    public static function reglas(): array
    {
        return [[
            'nombre' => ['required', 'string', 'max:120'],
            'tienda' => ['required', 'string', 'max:120'],
            'telefono' => ['required', 'string', 'max:30', function (string $campo, mixed $valor, \Closure $falla): void {
                if (Telefono::normalizar((string) $valor) === null) {
                    $falla('Escribe tu celular de WhatsApp: en Bolivia, 8 dígitos (71234567); de otro país, elige el país a la izquierda.');
                }
            }],
            'que_vende' => ['required', 'string', 'max:200'],
            'red_social' => ['nullable', 'string', 'max:255', function (string $campo, mixed $valor, \Closure $falla): void {
                if (filled($valor) && self::redSocial((string) $valor) === null) {
                    $falla('Pega el enlace de tu página de Facebook, Instagram o TikTok (o déjalo vacío).');
                }
            }],
            'zona' => ['nullable', 'string', 'max:120'],
            'acepto' => ['accepted'],
        ], [
            'nombre.required' => 'Escribe tu nombre.',
            'tienda.required' => 'Escribe el nombre de tu tienda o de tu página.',
            'telefono.required' => 'Escribe tu celular de WhatsApp.',
            'que_vende.required' => 'Cuéntanos qué vendes.',
            'acepto.accepted' => 'Para enviar tu solicitud, acepta los términos.',
            '*.max' => 'Es demasiado largo.',
        ]];
    }

    /**
     * Guarda una solicitud que llegó del sitio y avisa en la campana. Si ese celular ya tiene una sin revisar, la pone al
     * día en vez de crear otra (y no vuelve a avisar). Devuelve null si ya hay demasiadas sin revisar.
     *
     * @param  array<string, mixed>  $datos  ya validados con reglas()
     */
    public static function recibir(array $datos, ?string $ip): ?SolicitudVendedor
    {
        $telefono = Telefono::normalizar((string) $datos['telefono']);
        $campos = [
            'nombre' => self::limpio($datos['nombre'] ?? '', 120),
            'tienda' => self::limpio($datos['tienda'] ?? '', 120),
            'que_vende' => self::limpio($datos['que_vende'] ?? '', 200),
            'red_social' => filled($datos['red_social'] ?? null) ? self::redSocial((string) $datos['red_social']) : null,
            'zona' => filled($datos['zona'] ?? null) ? self::limpio((string) $datos['zona'], 120) : null,
            'ip' => $ip,
        ];

        $existente = SolicitudVendedor::query()->where('telefono', $telefono)->where('estado', 'pendiente')->first();

        if ($existente !== null) {
            $existente->update($campos);

            return $existente;
        }

        if (self::pendientes() >= self::MAXIMO_PENDIENTES) {
            return null;
        }

        $solicitud = SolicitudVendedor::create($campos + ['telefono' => $telefono]);
        self::avisar($solicitud);

        return $solicitud;
    }

    /**
     * Las reglas de «Quiero que me avisen» (App\Services\ProximaSucursal): lo justo para escribirle cuando abra.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    public static function reglasDeEspera(): array
    {
        [$reglas, $mensajes] = self::reglas();

        return [
            array_intersect_key($reglas, array_flip(['nombre', 'tienda', 'telefono', 'acepto'])),
            ['acepto.accepted' => 'Para avisarte, acepta que te escribamos.'] + $mensajes,
        ];
    }

    /**
     * Anota a una tienda que quiere que le avisen cuando abra esa sucursal. No suma a las que faltan revisar (no hay nada
     * que hacer hasta que abra), pero llega a la campana. El mismo celular, otra vez, se pone al día. Null si ya hay
     * demasiadas.
     *
     * @param  array<string, mixed>  $datos  ya validados con reglasDeEspera()
     */
    public static function anotarEnEspera(array $datos, Sucursal $sucursal, ?string $ip): ?SolicitudVendedor
    {
        $telefono = Telefono::normalizar((string) $datos['telefono']);
        $campos = [
            'nombre' => self::limpio($datos['nombre'], 120),
            'tienda' => self::limpio($datos['tienda'], 120),
            'ip' => $ip,
        ];
        $enEspera = SolicitudVendedor::query()->where('estado', 'en_espera')->where('sucursal_id', $sucursal->getKey());
        $existente = (clone $enEspera)->where('telefono', $telefono)->first();

        if ($existente !== null) {
            $existente->update($campos);

            return $existente;
        }

        if ($enEspera->count() >= self::MAXIMO_EN_ESPERA) {
            return null;
        }

        $solicitud = new SolicitudVendedor($campos + ['telefono' => $telefono, 'que_vende' => '', 'sucursal_id' => $sucursal->getKey()]);
        $solicitud->forceFill(['estado' => 'en_espera'])->save();
        self::avisar($solicitud);

        return $solicitud;
    }

    /** Cuántas faltan revisar (el número del menú). */
    public static function pendientes(): int
    {
        return SolicitudVendedor::query()->where('estado', 'pendiente')->count();
    }

    /**
     * «Aprobar»: crea el vendedor de ese celular (o la une al que ya había: ese ya tiene su enlace y su nombre) y queda
     * en la bitácora. Revisa y cambia en una sola consulta: si dos personas aprueban a la vez, cuenta una. Null si ya no
     * estaba pendiente.
     */
    public static function aprobar(SolicitudVendedor $solicitud, User $quien): ?Vendedor
    {
        $cambiadas = SolicitudVendedor::query()
            ->whereKey($solicitud->getKey())
            ->whereIn('estado', self::SIN_REVISAR)
            ->update(['estado' => 'aprobada', 'revisada_por' => $quien->getKey(), 'revisada_at' => now()]);

        if ($cambiadas === 0) {
            return null;
        }

        $vendedor = Vendedor::query()->where('telefono', $solicitud->telefono)->first()
            ?? Vendedor::create(['telefono' => $solicitud->telefono, 'nombre' => $solicitud->tienda ?: $solicitud->nombre]);

        $solicitud->forceFill(['vendedor_id' => $vendedor->getKey()])->save();

        Bitacora::anotar('vendedores', 'Aprobó la solicitud de ' . $solicitud->tienda, $vendedor, [
            Bitacora::dato('Nombre', $solicitud->nombre),
            Bitacora::dato('Celular', Telefono::corto($solicitud->telefono)),
            Bitacora::dato('Qué vende', $solicitud->que_vende),
            Bitacora::dato('Página', $solicitud->red_social),
        ]);

        $solicitud->refresh();

        return $vendedor;
    }

    /** «Rechazar», con un motivo opcional, solo para el personal. False si ya no estaba pendiente. */
    public static function rechazar(SolicitudVendedor $solicitud, User $quien, ?string $motivo = null): bool
    {
        $motivo = filled($motivo) ? self::limpio((string) $motivo, 255) : null;

        $cambiadas = SolicitudVendedor::query()
            ->whereKey($solicitud->getKey())
            ->whereIn('estado', self::SIN_REVISAR)
            ->update(['estado' => 'rechazada', 'motivo' => $motivo, 'revisada_por' => $quien->getKey(), 'revisada_at' => now()]);

        if ($cambiadas === 0) {
            return false;
        }

        Bitacora::anotar('vendedores', 'Rechazó la solicitud de ' . $solicitud->tienda, null, [
            Bitacora::dato('Nombre', $solicitud->nombre),
            Bitacora::dato('Celular', Telefono::corto($solicitud->telefono)),
            Bitacora::dato('Por qué', $motivo),
        ]);

        $solicitud->refresh();

        return true;
    }

    /**
     * Borra las rechazadas de hace más de DIAS_RECHAZADAS días y las que esperan una sucursal hace más de un año. Lo hace
     * la lista de solicitudes al abrirse.
     */
    public static function olvidarViejas(): int
    {
        return SolicitudVendedor::query()
            ->where(fn ($q) => $q->where('estado', 'rechazada')->where('revisada_at', '<', now()->subDays(self::DIAS_RECHAZADAS)))
            ->orWhere(fn ($q) => $q->where('estado', 'en_espera')->where('created_at', '<', now()->subDays(self::DIAS_EN_ESPERA)))
            ->delete();
    }

    /** El mensaje para verificarlo por WhatsApp, de "usted", antes de aprobar. */
    public static function mensaje(SolicitudVendedor $solicitud): string
    {
        $nombre = Str::of(trim($solicitud->nombre))->explode(' ')->first();

        $hola = 'Hola' . ($nombre ? ", {$nombre}" : '') . '. Le escribimos de Encarbox: ';

        // Quien esperaba una sucursal: lo que se le dice cambia el día que abre
        if ($solicitud->estado === 'en_espera') {
            $lugar = $solicitud->sucursal?->nombre ?? 'la nueva oficina';

            return $hola . ($solicitud->sucursal?->activa
                ? "ya abrimos en {$lugar}. ¿Quiere empezar a dejarnos los pedidos de " . trim($solicitud->tienda) . '? Le explicamos cómo. ¡Gracias!'
                : 'gracias por anotar a ' . trim($solicitud->tienda) . " para nuestra oficina de {$lugar}. Le avisaremos apenas abramos. ¿Qué productos vende y cuántos pedidos tiene por semana?");
        }

        return $hola . 'recibimos su solicitud para enviar los pedidos de '
            . trim($solicitud->tienda) . ' con nosotros. ¿En qué horario le podemos llamar para confirmar sus datos? ¡Gracias!';
    }

    /** El WhatsApp de la oficina con ese mensaje (wa.me, gratis). Null si el celular no sirve. */
    public static function enlaceWhatsapp(SolicitudVendedor $solicitud): ?string
    {
        $numero = Telefono::paraWhatsapp($solicitud->telefono);

        return $numero !== null ? 'https://wa.me/' . $numero . '?text=' . rawurlencode(self::mensaje($solicitud)) : null;
    }

    /**
     * ¿Su aviso de la campana sigue haciendo falta? Mientras la solicitud siga sin revisar. El de quien espera una
     * sucursal, tres días: no hay nada que hacer hasta que abra, y se quedaría meses en la campana.
     */
    public static function sigueValiendo(array $aviso): bool
    {
        $id = (int) ($aviso['solicitud'] ?? 0);

        return $id > 0 && SolicitudVendedor::query()->whereKey($id)
            ->where(fn ($q) => $q->where('estado', 'pendiente')
                ->orWhere(fn ($q) => $q->where('estado', 'en_espera')->where('created_at', '>=', now()->subDays(3))))
            ->exists();
    }

    /**
     * Un enlace de Facebook, Instagram o TikTok, con https y sin lo que le agrega la app al compartirlo. Null si no es de
     * esas páginas (o no es un enlace).
     */
    public static function redSocial(string $texto): ?string
    {
        $texto = trim($texto);

        if ($texto === '' || preg_match('/\s/', $texto)) {
            return null;
        }

        $url = preg_match('#^https?://#i', $texto) ? $texto : 'https://' . ltrim($texto, '/');
        $partes = parse_url($url);
        $host = strtolower((string) ($partes['host'] ?? ''));

        if ($host === '' || ! empty($partes['user']) || ! empty($partes['pass']) || isset($partes['port'])) {
            return null;
        }

        foreach (self::REDES as $red) {
            if ($host === $red || str_ends_with($host, '.' . $red)) {
                return 'https://' . $host . ($partes['path'] ?? '');
            }
        }

        return null;
    }

    /** La campana de quienes registran (administradores y caja): «Nueva solicitud de vendedor». */
    private static function avisar(SolicitudVendedor $solicitud): void
    {
        $quien = trim($solicitud->nombre) . ' (' . trim($solicitud->tienda) . ')';
        $espera = $solicitud->estado === 'en_espera' ? $solicitud->sucursal?->nombre : null;

        try {
            AvisosPanel::publicar(
                Permisos::quienesPueden(Permisos::REGISTRAR)->get(),
                $espera ? "Una tienda espera que abramos en {$espera}" : 'Nueva solicitud de vendedor',
                $espera
                    ? "{$quien} dejó su celular para que le avisemos. Está en Vendedores → Solicitudes."
                    : "{$quien} quiere enviar sus pedidos con nosotros. "
                        . 'Escríbele o llámalo para verificar sus datos y apruébala en Vendedores → Solicitudes.',
                'heroicon-o-building-storefront',
                'info',
                SolicitudVendedorResource::getUrl(),
                ['tipo' => self::AVISO, 'solicitud' => $solicitud->getKey()],
            );
        } catch (Throwable $e) {
            // El aviso es un extra: la solicitud ya quedó guardada y se ve en la lista
            report($e);
        }
    }

    /** Sin saltos de línea ni espacios de más, y no más largo de lo que entra. */
    private static function limpio(mixed $texto, int $largo): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $texto)), 0, $largo);
    }
}
