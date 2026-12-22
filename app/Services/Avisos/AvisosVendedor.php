<?php

namespace App\Services\Avisos;

use App\Filament\Pages\Casilleros;
use App\Jobs\AvisarAlVendedor;
use App\Models\Package;
use App\Models\Recojo;
use App\Models\SolicitudPaquete;
use App\Models\SuscripcionVendedor;
use App\Models\Vendedor;
use App\Services\PedirRecojo;
use App\Services\Sucursales;
use App\Support\Demo;
use App\Support\Navegador;
use App\Support\Telefono;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Los avisos al celular de los vendedores (27 de noviembre, a pedido de Franz): en su página (/v/…) los activa una vez,
 * con la campanita de arriba, y su celular le avisa, aunque la página esté cerrada, cuando recibimos sus paquetes, cuando
 * se entrega uno, cuando no encontramos al destinatario y cuando la oficina confirma su recojo. Elige cuáles quiere
 * (también lo pidió Franz: a alguno le pueden molestar). Gratis: no pasan por Meta, como los del personal
 * (App\Services\Avisos\AvisosCelular), con la misma clave del sistema y el mismo protocolo (WebPush).
 *
 * Lo que eligió Franz: los cuatro; uno por paquete; al momento, aunque la oficina esté cerrada; y un aviso arriba de su
 * página para activarlos, además de la campanita. Cada aviso va por la cola (AvisarAlVendedor): nunca frena el registro,
 * la entrega ni el recojo, y al salir vuelve a mirar si todavía vale.
 *
 * Un celular recibe los avisos de un solo vendedor (el último que los activó ahí): el navegador da una sola suscripción
 * para todas las páginas /v/. Al cambiarle el enlace, sus celulares se borran: el enlace de antes ya no es suyo.
 */
final class AvisosVendedor
{
    /** Qué avisos hay, con lo que se le muestra al vendedor para elegir (de «usted»). */
    public const TIPOS = [
        'recibido' => ['titulo' => 'Recibimos sus paquetes', 'detalle' => 'Cuando los registramos en nuestra oficina.'],
        'entregado' => ['titulo' => 'Entregamos un paquete', 'detalle' => 'Cuando su cliente lo recibe, en la oficina o en su domicilio.'],
        'no_estaba' => ['titulo' => 'No encontramos a su cliente', 'detalle' => 'Cuando fuimos a entregarlo y no estaba: el paquete vuelve a la oficina.'],
        'recojo' => ['titulo' => 'Su recojo', 'detalle' => 'Cuando confirmamos el día y quién pasa a recoger sus pedidos.'],
    ];

    /**
     * Los que no se eligen aparte. «Llegó a la otra sucursal» (22 de diciembre) va con «Recibimos sus paquetes»: quien ya
     * tenía elegidos los suyos no lo tendría entre ellos, y no se enteraría de que existe.
     */
    private const VA_CON = ['llego' => 'recibido'];

    /** Los que llegan siempre, si activó los avisos: la respuesta a algo que ella misma pidió (22 de diciembre). */
    private const SIEMPRE = ['respuesta'];

    /** Cuánto se espera para avisar que llegaron: se escanean uno por uno, y así va uno solo con todos. */
    public const MINUTOS_LLEGO = 5;

    /** Los que elige en su página. Lo de las sucursales se dice recién cuando hay más de una. */
    public static function tipos(): array
    {
        $tipos = self::TIPOS;

        if (Sucursales::hayVarias()) {
            $tipos['recibido']['detalle'] = 'Cuando los registramos en nuestra oficina y, si van a otra sucursal, cuando llegan.';
        }

        return $tipos;
    }

    /** Como mucho estos celulares por vendedor: se quitan los que hace más que no se ponen al día. */
    public const MAXIMO_EQUIPOS = 5;

    // ── Lo que pasa en la oficina ─────────────────────────────────────────────────────────────────────────

    /** Se registraron sus paquetes: un aviso por recibo (lote), con cuántos son y para quiénes. */
    public static function alRegistrar(Package $paquete): void
    {
        self::programar('recibido', self::vendedorDe($paquete), (int) $paquete->getKey());
    }

    /**
     * Se recibieron en la otra sucursal (App\Services\Traslados::recibir; lo pidió Franz el 22 de diciembre). Un aviso por
     * vendedor y sucursal, unos minutos después, con todos los que llegaron en ese rato.
     *
     * @param  Collection<int, Package>  $paquetes
     */
    public static function alLlegar(Collection $paquetes): void
    {
        foreach ($paquetes->groupBy(fn (Package $p): string => Telefono::normalizar($p->remitente_telefono) . '|' . $p->sucursal_id) as $suyos) {
            try {
                $vendedor = self::vendedorDe($suyos->first());

                if ($vendedor !== null && self::equipos($vendedor, 'llego') !== []
                    && Cache::add("vendedor.llego.{$vendedor->getKey()}.{$suyos->first()->sucursal_id}", true, now()->addMinutes(self::MINUTOS_LLEGO))) {
                    self::programar('llego', $vendedor, (int) $suyos->first()->getKey(), self::MINUTOS_LLEGO);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Se entregó uno de sus paquetes, en la oficina o a domicilio. */
    public static function alEntregar(Package $paquete): void
    {
        self::programar('entregado', self::vendedorDe($paquete), (int) $paquete->getKey());
    }

    /** El repartidor no encontró al destinatario: el paquete vuelve a la oficina. */
    public static function alNoEstar(Package $paquete): void
    {
        self::programar('no_estaba', self::vendedorDe($paquete), (int) $paquete->getKey());
    }

    /** La oficina eligió quién va a su recojo, o le cambió el día o el horario con alguien ya elegido. */
    public static function alConfirmarRecojo(Recojo $recojo): void
    {
        self::programar('recojo', $recojo->vendedor, (int) $recojo->getKey());
    }

    /** La oficina respondió lo que pidió sobre un paquete (App\Services\SolicitudesPaquete). */
    public static function alResponder(SolicitudPaquete $solicitud): void
    {
        self::programar('respuesta', $solicitud->vendedor, (int) $solicitud->getKey());
    }

    /** El vendedor que dejó este paquete, si está anotado (no lo anota: eso es del registro). */
    public static function vendedorDe(Package $paquete): ?Vendedor
    {
        $telefono = Telefono::normalizar($paquete->remitente_telefono);

        return $telefono !== null ? Vendedor::query()->where('telefono', $telefono)->first() : null;
    }

    /**
     * Deja el aviso en la cola, solo si alguno de sus celulares lo quiere. Nunca frena lo que lo pidió: si algo falla,
     * queda anotado y sigue. Después de confirmar la transacción en la que se pidió (si la hay), así no avisa algo que
     * al final no se guardó.
     */
    private static function programar(string $tipo, ?Vendedor $vendedor, int $sujeto, int $minutos = 0): void
    {
        try {
            // En la demo no: varias personas abren la página del mismo vendedor de ejemplo
            if ($vendedor === null || Demo::activo() || self::equipos($vendedor, $tipo) === []) {
                return;
            }

            AvisarAlVendedor::dispatch($tipo, (int) $vendedor->getKey(), $sujeto)->afterCommit()->delay($minutos > 0 ? now()->addMinutes($minutos) : null);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * El aviso tal como le llega al vendedor (de «usted»), o null si ya no vale (el paquete se borró, ya no está
     * entregado, el recojo se canceló o se quedó sin nadie). Lo arma la cola al salir, con lo de ese momento.
     *
     * @return ?array{datos: array{titulo: string, cuerpo: string, url: string, etiqueta: string}, tema: string}
     */
    public static function mensaje(string $tipo, Vendedor $vendedor, int $sujeto): ?array
    {
        $aviso = match ($tipo) {
            'recibido' => self::mensajeRecibido($vendedor, $sujeto),
            'llego' => self::mensajeLlego($vendedor, $sujeto),
            'entregado' => self::mensajeEntregado($vendedor, $sujeto),
            'no_estaba' => self::mensajeNoEstaba($vendedor, $sujeto),
            'recojo' => self::mensajeRecojo($vendedor, $sujeto),
            'respuesta' => self::mensajeRespuesta($vendedor, $sujeto),
            default => null,
        };

        if ($aviso === null) {
            return null;
        }

        [$titulo, $cuerpo, $etiqueta, $seccion] = $aviso;

        return [
            'datos' => [
                'titulo' => $titulo,
                'cuerpo' => $cuerpo,
                // Su página, en la pestaña de lo que se avisa. El service worker solo abre direcciones de /v/
                'url' => route('vendedor', ['enlace' => $vendedor->enlace], false) . ($seccion !== null ? '#' . $seccion : ''),
                // Con la misma etiqueta, el aviso nuevo de lo mismo reemplaza al de antes en el celular
                'etiqueta' => $etiqueta,
            ],
            'tema' => $etiqueta,
        ];
    }

    /** @return ?array{0: string, 1: string, 2: string, 3: ?string} */
    private static function mensajeRecibido(Vendedor $vendedor, int $sujeto): ?array
    {
        $primero = self::paqueteDe($vendedor, $sujeto);

        if ($primero === null || $primero->lote === null) {
            return null;
        }

        $paquetes = Package::query()
            ->where('lote', $primero->lote)
            ->where('remitente_telefono', $vendedor->telefono)
            ->orderBy('id')
            ->get(['id', 'codigo', 'destinatario_nombre']);

        if ($paquetes->count() === 1) {
            $uno = $paquetes->first();

            return ['Recibimos su paquete', 'Su paquete para ' . self::quien($uno) . ' ya está en nuestra oficina.', 'recibo-' . $primero->lote, null];
        }

        $para = self::para($paquetes);

        return [
            'Recibimos sus ' . $paquetes->count() . ' paquetes',
            "Recibo {$primero->lote}: sus paquetes para {$para} ya están en nuestra oficina.",
            'recibo-' . $primero->lote,
            null,
        ];
    }

    /** Para quiénes son: «María F., Juan P. y Ana R.», o los dos primeros y cuántos más. */
    private static function para(Collection $paquetes): string
    {
        $nombres = $paquetes->map(fn (Package $p): string => Casilleros::nombreCorto((string) $p->destinatario_nombre))->values();

        return $nombres->count() <= 3
            ? $nombres->slice(0, -1)->implode(', ') . ' y ' . $nombres->last()
            : $nombres->take(2)->implode(', ') . ' y ' . ($nombres->count() - 2) . ' más';
    }

    /** @return ?array{0: string, 1: string, 2: string, 3: ?string} */
    private static function mensajeLlego(Vendedor $vendedor, int $sujeto): ?array
    {
        $primero = self::paqueteDe($vendedor, $sujeto);

        if ($primero === null || $primero->llego_at === null) {
            return null;
        }

        // El primero que se recibió y los que siguieron, que todavía esperan ahí
        $paquetes = Package::query()
            ->where('remitente_telefono', $vendedor->telefono)
            ->where('sucursal_id', $primero->sucursal_id)
            ->where('estado', 'pendiente')
            ->where('llego_at', '>=', $primero->llego_at)
            ->orderBy('id')
            ->get(['id', 'codigo', 'destinatario_nombre']);
        $donde = $primero->sucursal?->nombre ?? 'la otra sucursal';

        return match ($paquetes->count()) {
            0 => null,
            1 => ["Su paquete llegó a {$donde}", 'Su paquete para ' . self::quien($paquetes->first()) . " ya está en nuestra oficina de {$donde}: su cliente ya puede recogerlo.", 'llego-' . $sujeto, null],
            default => ["Llegaron sus {$paquetes->count()} paquetes a {$donde}", 'Sus paquetes para ' . self::para($paquetes) . " ya están en nuestra oficina de {$donde}: sus clientes ya pueden recogerlos.", 'llego-' . $sujeto, null],
        };
    }

    /** @return ?array{0: string, 1: string, 2: string, 3: ?string} */
    private static function mensajeEntregado(Vendedor $vendedor, int $sujeto): ?array
    {
        $paquete = self::paqueteDe($vendedor, $sujeto);

        if ($paquete === null || $paquete->estado !== 'entregado') {
            return null;
        }

        $donde = $paquete->domicilio ? 'en su domicilio' : 'en nuestra oficina';

        return ['Paquete entregado', 'Entregamos su paquete para ' . self::quien($paquete) . " {$donde}.", 'paquete-' . $paquete->getKey(), null];
    }

    /** @return ?array{0: string, 1: string, 2: string, 3: ?string} */
    private static function mensajeNoEstaba(Vendedor $vendedor, int $sujeto): ?array
    {
        $paquete = self::paqueteDe($vendedor, $sujeto);

        if ($paquete === null || $paquete->estado !== 'pendiente' || $paquete->domicilio_estado !== 'no_estaba') {
            return null;
        }

        return [
            'No encontramos a su cliente',
            'Fuimos a entregar su paquete para ' . self::quien($paquete) . ', pero no estaba. El paquete volvió a nuestra oficina: puede avisarle a su cliente.',
            'paquete-' . $paquete->getKey(),
            null,
        ];
    }

    /** @return ?array{0: string, 1: string, 2: string, 3: ?string} */
    private static function mensajeRespuesta(Vendedor $vendedor, int $sujeto): ?array
    {
        $solicitud = SolicitudPaquete::query()->with('paquete')->whereKey($sujeto)->where('vendedor_id', $vendedor->getKey())->first();

        if ($solicitud?->paquete === null || ! in_array($solicitud->estado, ['aceptada', 'rechazada'], true)) {
            return null;
        }

        $si = $solicitud->estado === 'aceptada';
        $quien = Casilleros::nombreCorto((string) $solicitud->paquete->destinatario_nombre) . " ({$solicitud->paquete->codigo})";
        [$titulo, $cuerpo] = $solicitud->tipo === SolicitudPaquete::CELULAR
            ? [$si ? 'Corregimos el celular' : 'No cambiamos el celular', "El de {$quien}."]
            : [$si ? 'Puede pasar por su paquete' : 'No podemos devolverle el paquete', $si ? "El de {$quien} lo espera en nuestra oficina." : "El de {$quien}."];

        return [$titulo, $cuerpo . ($solicitud->respuesta !== null ? " «{$solicitud->respuesta}»" : ''), 'solicitud-' . $solicitud->getKey(), 'paquetes'];
    }

    /** @return ?array{0: string, 1: string, 2: string, 3: ?string} */
    private static function mensajeRecojo(Vendedor $vendedor, int $sujeto): ?array
    {
        $recojo = Recojo::query()->with('repartidor')->whereKey($sujeto)->where('vendedor_id', $vendedor->getKey())->first();

        if ($recojo === null || $recojo->estado !== 'pendiente' || $recojo->repartidor_id === null) {
            return null;
        }

        $franja = PedirRecojo::franja($recojo->franja);
        // De quien va, solo su primer nombre (como en su página y en el seguimiento de un paquete)
        $quien = $recojo->repartidor?->name ? strtok(trim($recojo->repartidor->name), ' ') : null;

        return [
            'Su recojo está confirmado',
            'Pasamos a recoger sus pedidos el ' . PedirRecojo::dia($recojo) . ($franja ? ', ' . $franja : '') . '.'
                . ($quien ? " Los recoge {$quien}." : ''),
            'recojo-' . $recojo->getKey(),
            'recojo',
        ];
    }

    /** El paquete, solo si es de este vendedor (por su celular de remitente). */
    private static function paqueteDe(Vendedor $vendedor, int $id): ?Package
    {
        $paquete = Package::query()->find($id);

        return $paquete !== null && Telefono::normalizar($paquete->remitente_telefono) === $vendedor->telefono ? $paquete : null;
    }

    /** "María F. (ENB-K3A7UV)": el nombre corto de su cliente y el número del paquete, como en su página. */
    private static function quien(Package $paquete): string
    {
        return Casilleros::nombreCorto((string) $paquete->destinatario_nombre) . " ({$paquete->codigo})";
    }

    /**
     * Manda el aviso a los celulares del vendedor que lo quieren y anota cómo le fue a cada uno. Devuelve a cuántos llegó.
     */
    public static function mandar(string $tipo, Vendedor $vendedor, array $aviso): int
    {
        $llegaron = 0;

        foreach (self::equipos($vendedor, $tipo) as $equipo) {
            $resultado = WebPush::enviar($equipo, $aviso['datos'], $aviso['tema'] ?? null);
            self::anotar($equipo, $resultado);

            if ($resultado['resultado'] === 'ok') {
                $llegaron++;
            }
        }

        return $llegaron;
    }

    /** @return list<SuscripcionVendedor> sus celulares que quieren ese aviso */
    private static function equipos(Vendedor $vendedor, string $tipo): array
    {
        return SuscripcionVendedor::query()
            ->where('vendedor_id', $vendedor->getKey())
            ->get()
            ->filter(fn (SuscripcionVendedor $equipo): bool => in_array($tipo, self::SIEMPRE, true) || $equipo->quiere(self::VA_CON[$tipo] ?? $tipo))
            ->values()
            ->all();
    }

    // ── Sus celulares (la campanita de su página) ──────────────────────────────────────────────────────────

    /**
     * Lo que necesita su página para la campanita (public/js/vendedor-avisos.js): la clave del sistema, a dónde
     * guardar y quitar, y los avisos para elegir.
     */
    public static function paraLaPagina(Vendedor $vendedor): array
    {
        return [
            'clave' => WebPush::clavePublica(),
            'token' => csrf_token(),
            // El service worker de su página (el mismo que la instala como una app), donde se muestran los avisos
            'sw' => asset('sw-vendedor.js'),
            'alcance' => url('/v') . '/',
            'guardar' => route('vendedor.avisos', ['enlace' => $vendedor->enlace]),
            'quitar' => route('vendedor.avisos.quitar', ['enlace' => $vendedor->enlace]),
            'tipos' => collect(self::tipos())->map(fn (array $tipo, string $clave): array => ['clave' => $clave] + $tipo)->values()->all(),
        ];
    }

    /**
     * Anota (o pone al día) este celular a nombre del vendedor, con los avisos que eligió ($tipos; null: deja los que
     * tenía, o todos si es nuevo). Si ese celular recibía los de otro vendedor, pasa a este. $activar: lo pidió el
     * vendedor con «Activar avisos» (y no la página al ponerse al día sola): un celular nuevo recibe en el momento un
     * aviso de bienvenida, que le confirma que llegan.
     *
     * @param  ?list<string>  $tipos
     * @return array{tipos: list<string>, nuevo: bool}
     */
    public static function guardar(Vendedor $vendedor, string $endpoint, string $p256dh, string $auth, ?string $agente, ?array $tipos, bool $activar = false): array
    {
        $huella = self::huellaDe($endpoint);
        $equipo = SuscripcionVendedor::query()->where('huella', $huella)->first();
        $nuevo = $equipo === null || (int) $equipo->vendedor_id !== (int) $vendedor->getKey();

        $equipo ??= new SuscripcionVendedor(['huella' => $huella]);
        $equipo->fill([
            'vendedor_id' => $vendedor->getKey(),
            'endpoint' => $endpoint,
            'p256dh' => $p256dh,
            'auth' => $auth,
            'equipo' => mb_substr(Navegador::resumen($agente), 0, 80),
            'tipos' => $tipos !== null ? self::soloValidos($tipos) : ($nuevo ? null : $equipo->tipos),
        ]);
        // touch: aunque no cambie nada, cuenta como «al día» (los que hace más que no se ponen al día son los que sobran)
        $equipo->forceFill(['error' => null, 'fallos' => 0])->touch();

        $sobran = SuscripcionVendedor::query()
            ->where('vendedor_id', $vendedor->getKey())
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->pluck('id')
            ->slice(self::MAXIMO_EQUIPOS);

        if ($sobran->isNotEmpty()) {
            SuscripcionVendedor::query()->whereKey($sobran->all())->delete();
        }

        if ($nuevo && $activar) {
            self::bienvenida($equipo);
        }

        return ['tipos' => self::elegidos($equipo), 'nuevo' => $nuevo];
    }

    /** Quita los avisos de ese celular (lo pide quien lo tiene en la mano, en su página). */
    public static function quitar(Vendedor $vendedor, string $endpoint): void
    {
        SuscripcionVendedor::query()
            ->where('vendedor_id', $vendedor->getKey())
            ->where('huella', self::huellaDe($endpoint))
            ->delete();
    }

    /** En cuántos celulares recibe avisos (para Vendedores, en el panel). */
    public static function cuantos(Vendedor $vendedor): int
    {
        return $vendedor->relationLoaded('suscripcionesAvisos')
            ? $vendedor->suscripcionesAvisos->count()
            : SuscripcionVendedor::query()->where('vendedor_id', $vendedor->getKey())->count();
    }

    /** @return list<string> los avisos que quiere ese celular, en el orden de TIPOS */
    public static function elegidos(SuscripcionVendedor $equipo): array
    {
        return array_values(array_filter(array_keys(self::TIPOS), fn (string $tipo): bool => $equipo->quiere($tipo)));
    }

    /** @param  list<mixed>  $tipos */
    private static function soloValidos(array $tipos): array
    {
        return array_values(array_filter(array_keys(self::TIPOS), fn (string $tipo): bool => in_array($tipo, $tipos, true)));
    }

    public static function huellaDe(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    /** Al activarlos: un aviso en el momento, para que vea cómo le llegan. */
    private static function bienvenida(SuscripcionVendedor $equipo): void
    {
        try {
            $vendedor = $equipo->vendedor;

            self::anotar($equipo, WebPush::enviar($equipo, [
                'titulo' => 'Avisos de Encarbox',
                'cuerpo' => 'Listo: así le avisaremos en este celular. Puede elegir qué avisos recibir con la campanita de su página.',
                'url' => route('vendedor', ['enlace' => $vendedor->enlace], false),
                'etiqueta' => 'bienvenida',
            ], 'bienvenida'));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Cómo le fue al último aviso de un celular. Si el navegador ya no lo recibe (404 o 410), se quita. */
    private static function anotar(SuscripcionVendedor $equipo, array $resultado): void
    {
        try {
            if ($resultado['resultado'] === 'ok') {
                $equipo->forceFill(['enviado_at' => now(), 'error' => null, 'fallos' => 0])->save();

                return;
            }

            // Sin la dirección (que es casi una clave): de qué servicio y de qué vendedor
            Log::warning('Avisos: no llegó a ' . ($equipo->equipo ?: 'un celular') . ' del vendedor ' . $equipo->vendedor_id
                . ' (' . (parse_url((string) $equipo->endpoint, PHP_URL_HOST) ?: 'sin dirección') . '): '
                . ($resultado['detalle'] ?? 'sin detalle'));

            if ($resultado['resultado'] === 'ya_no_existe') {
                $equipo->delete();

                return;
            }

            $equipo->forceFill([
                'error' => mb_substr((string) $resultado['detalle'], 0, 200),
                'fallos' => min(255, (int) $equipo->fallos + 1),
            ])->save();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
