<?php

namespace App\Services;

use App\Models\Package;
use App\Models\PosicionRepartidor;
use App\Support\Domicilio;
use App\Support\EstadoDomicilio;
use App\Support\Telefono;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;

/**
 * El seguimiento del paquete en la web (encarbox.org/seguimiento), de la parte 5 del plan del 17 de noviembre.
 *
 * Lo que decidió Franz: se ve sin cuenta, con el número de paquete y los últimos 4 dígitos del celular del
 * destinatario (un remitente también puede, porque conoce ese celular). Muestra el estado con sus fechas y,
 * mientras el paquete va en camino, un mapa con el repartidor y el punto de entrega, y el nombre y el celular
 * de quien lo lleva. Nunca muestra montos (ni el almacenaje, lo decidió Franz el 18 de noviembre, ni el
 * domicilio), ni el nombre del cliente, ni la dirección escrita. Cada consulta queda en el registro de accesos.
 *
 * Al cliente nunca se le habla de un plazo de pago ni de un cobro vencido (mira "Reglas del negocio" en
 * CLAUDE.md): un cobro vencido se ve igual que uno que espera el pago. Y el día de entrega se dice recién con
 * el pago confirmado: antes es tentativo.
 */
final class SeguimientoPaquete
{
    /** Consultas fallidas desde una misma conexión antes de frenarla: así nadie encuentra paquetes probando números. */
    public const INTENTOS = 10;

    /** Por cuántos minutos se frena. */
    public const MINUTOS_FRENO = 15;

    /**
     * Consultas fallidas de un mismo número de paquete en un día, sumando todas las conexiones (23 de diciembre, lo aprobó
     * Franz): el freno de arriba no alcanza contra quien ya tiene un número y prueba los 4 dígitos desde muchas conexiones
     * o de a poco. Con esto, recorrer los 10.000 le llevaría casi un año.
     */
    public const INTENTOS_PAQUETE = 30;

    /** Cada cuántos segundos se actualiza sola la página mientras el paquete va en camino. */
    public const SEGUNDOS_EN_RUTA = 30;

    /** Y mientras se prepara la entrega a domicilio (el pago, el día): cambia menos seguido. */
    public const SEGUNDOS_PREPARANDO = 60;

    /** En la sesión quedan los paquetes que esa persona ya abrió con sus 4 dígitos: no tiene que escribirlos de nuevo. */
    private const SESION = 'seguimiento';

    /** "enb-k3a7uv", "K3A7UV" o " ENB K3A7UV " → "ENB-K3A7UV". Null si no tiene la forma de un número de paquete. */
    public static function codigo(?string $texto): ?string
    {
        $limpio = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $texto));

        if (strlen($limpio) === 9 && str_starts_with($limpio, 'ENB')) {
            $limpio = substr($limpio, 3);
        }

        return preg_match('/^[A-Z0-9]{6}$/', $limpio) === 1 ? 'ENB-' . $limpio : null;
    }

    /** Los últimos 4 dígitos de un celular: "4567" de +59171234567. */
    public static function ultimosDigitos(?string $telefono): ?string
    {
        $digitos = (string) preg_replace('/\D+/', '', (string) $telefono);

        return strlen($digitos) >= 4 ? substr($digitos, -4) : null;
    }

    /** El paquete de ese número con ese celular, o null. No dice cuál de los dos no coincidió. */
    public static function buscar(string $codigo, string $digitos): ?Package
    {
        $paquete = Package::query()->where('codigo', $codigo)->first();
        $suyos = $paquete !== null ? self::ultimosDigitos($paquete->destinatario_telefono) : null;

        return $suyos !== null && hash_equals($suyos, $digitos) ? $paquete : null;
    }

    /** Si ese número ya no se consulta hoy. Exista o no: el freno no puede decir cuáles son de verdad. */
    public static function paqueteFrenado(string $codigo): bool
    {
        return RateLimiter::tooManyAttempts(self::llavePaquete($codigo), self::INTENTOS_PAQUETE);
    }

    /** Anota una consulta fallida de ese número. True solo en la que lo frena. */
    public static function falloDelPaquete(string $codigo): bool
    {
        return RateLimiter::hit(self::llavePaquete($codigo), 24 * 60 * 60) === self::INTENTOS_PAQUETE;
    }

    /** Con el día en la llave: a la medianoche de Bolivia empieza de cero. */
    private static function llavePaquete(string $codigo): string
    {
        return "seguimiento-paquete:{$codigo}:" . now()->toDateString();
    }

    /** Después de acertar los 4 dígitos, esa persona puede ver el paquete mientras dure su sesión. */
    public static function permitir(Package $paquete): void
    {
        session()->put(self::SESION . '.' . $paquete->getKey(), true);
    }

    public static function puedeVer(Package $paquete): bool
    {
        return session()->get(self::SESION . '.' . $paquete->getKey()) === true;
    }

    /** La dirección del seguimiento de un paquete, para los mensajes: https://encarbox.org/seguimiento/ENB-K3A7UV */
    public static function enlace(Package $paquete): string
    {
        return route('seguimiento.paquete', ['codigo' => $paquete->codigo]);
    }

    /**
     * Lo que muestra la página, ya en palabras para el cliente (de "usted").
     *
     * clave: de qué se trata (oficina, entregado, en_ruta…); titulo y texto: lo grande de arriba; pasos: el
     * recorrido, cada uno "hecho", "ahora", "aviso" o "falta"; oficina: si va la tarjeta de la oficina;
     * repartidor: quién lo lleva (solo en camino); mapa: si va el mapa; actualizar: cada cuántos segundos se
     * vuelve a mirar (null: no cambia solo); version: cambia cuando cambia algo de lo que se ve.
     *
     * @return array{clave: string, titulo: string, texto: string, pasos: array<int, array{titulo: string, detalle: ?string, estado: string}>, oficina: bool, repartidor: ?array{nombre: string, celular: ?string, llamar: ?string, whatsapp: ?string}, mapa: bool, actualizar: ?int, version: string}
     */
    public static function estado(Package $p): array
    {
        $estado = match (true) {
            $p->estado === 'entregado' => self::entregado($p),
            $p->estado === 'abandonado' => self::abandonado($p),
            $p->estado === 'devuelto' => self::devuelto($p),
            EnvioAOtroLugar::enviado($p) => self::enviado($p),
            $p->enCamino() => self::enCamino($p),
            // Tocó "Quiero domicilio" y falta su ubicación o su referencia: todavía no está marcado como domicilio
            in_array($p->domicilio_estado, ['esperando_ubicacion', 'esperando_referencia'], true) => self::aDomicilio($p, (string) $p->domicilio_estado),
            ! $p->domicilio => self::enOficina($p),
            default => self::aDomicilio($p, EstadoDomicilio::enMapa($p)),
        };

        $estado += ['oficina' => false, 'repartidor' => null, 'mapa' => false, 'actualizar' => null];
        $estado['version'] = substr(md5(json_encode([$estado['clave'], $estado['titulo'], $estado['texto'], $estado['pasos']])), 0, 12);

        return $estado;
    }

    /**
     * Para el mapa, que se actualiza solo mientras el paquete va en camino: dónde está el repartidor (si comparte
     * su ubicación) y el punto de entrega. "version" le dice a la página si cambió el estado y hay que recargarla.
     *
     * @return array{version: string, actualizar: ?int, destino: ?array{lat: float, lng: float}, repartidor: ?array{lat: float, lng: float, hace: int, hora: string}, sin_senal: int}
     */
    public static function enVivo(Package $p): array
    {
        $estado = self::estado($p);

        return [
            'version' => $estado['version'],
            'actualizar' => $estado['actualizar'],
            'destino' => $estado['mapa'] ? self::destino($p) : null,
            'repartidor' => $estado['mapa'] ? self::posicion($p) : null,
            'sin_senal' => UbicacionEnVivo::MINUTOS_SIN_SENAL * 60,
        ];
    }

    /** El punto de entrega: la ubicación que mandó el cliente. */
    public static function destino(Package $p): ?array
    {
        return $p->domicilio_lat !== null && $p->domicilio_lng !== null
            ? ['lat' => (float) $p->domicilio_lat, 'lng' => (float) $p->domicilio_lng]
            : null;
    }

    /** Dónde está quien lo lleva: su última ubicación de las últimas horas, si la está compartiendo. */
    public static function posicion(Package $p): ?array
    {
        if ($p->domicilio_repartidor_id === null) {
            return null;
        }

        $posicion = PosicionRepartidor::query()
            ->whereKey($p->domicilio_repartidor_id)
            ->where('updated_at', '>=', now()->subHours(12))
            ->first();

        return $posicion !== null ? [
            'lat' => (float) $posicion->lat,
            'lng' => (float) $posicion->lng,
            'hace' => max(0, (int) $posicion->updated_at->diffInSeconds(now())),
            'hora' => $posicion->updated_at->copy()->setTimezone(config('app.timezone'))->format('H:i'),
        ] : null;
    }

    private static function entregado(Package $p): array
    {
        // En la oración, "el 12 de noviembre a las 10:30"; en el recorrido, "12 de noviembre, 10:30"
        $cuando = $p->fecha_entrega !== null
            ? self::cuando($p->fecha_entrega, conHora: false) . ' a las ' . Carbon::instance($p->fecha_entrega)->setTimezone(config('app.timezone'))->format('H:i')
            : null;
        // Un domicilio que al final se entregó en la oficina deja de ser domicilio (CobroDomicilio::quitar)
        $porDomicilio = (bool) $p->domicilio;

        return [
            'clave' => 'entregado',
            'titulo' => 'Entregado',
            'texto' => match (true) {
                $porDomicilio && $cuando !== null => "Lo entregamos el {$cuando}.",
                $porDomicilio => 'Lo entregamos en la dirección que nos indicó.',
                $cuando !== null => "Se entregó en nuestra oficina el {$cuando}.",
                default => 'Se entregó en nuestra oficina.',
            },
            'pasos' => $porDomicilio
                ? [
                    self::recibido($p),
                    self::paso('Pago confirmado', self::fecha($p->domicilio_pagado_at), 'hecho'),
                    self::paso('En camino', self::fecha($p->domicilio_en_ruta_at), 'hecho'),
                    self::paso('Entregado', self::fecha($p->fecha_entrega), 'hecho'),
                ]
                : [
                    self::recibido($p),
                    self::paso('Listo para recoger', null, 'hecho'),
                    self::paso('Entregado', self::fecha($p->fecha_entrega), 'hecho'),
                ],
        ];
    }

    private static function abandonado(Package $p): array
    {
        return [
            'clave' => 'abandonado',
            'titulo' => 'Pasó el plazo de custodia',
            'texto' => 'Este paquete pasó el tiempo que lo guardamos. Para consultar por él, escríbanos por WhatsApp.',
            'pasos' => [
                self::recibido($p),
                self::paso('Pasó el plazo de custodia', null, 'aviso'),
            ],
        ];
    }

    /**
     * Se devolvió al remitente (App\Services\DevolucionRemitente): lo ve el comprador que canceló, y también el remitente.
     * Sin el motivo, que es cosa del personal.
     */
    private static function devuelto(Package $p): array
    {
        return [
            'clave' => 'devuelto',
            'titulo' => 'Se devolvió al remitente',
            'texto' => 'Este paquete ya no está en nuestra oficina: se le devolvió a quien lo envió. Si tiene consultas, comuníquese con su vendedor.',
            'pasos' => [
                self::recibido($p),
                self::paso('Devuelto al remitente', $p->devuelto_at ? self::fecha($p->devuelto_at) : null, 'hecho'),
            ],
        ];
    }

    /** Se despachó por una flota a otra ciudad (App\Services\EnvioAOtroLugar): a dónde y con quién, para que lo busque allá. */
    private static function enviado(Package $p): array
    {
        return [
            'clave' => 'enviado',
            'titulo' => EnvioAOtroLugar::etiqueta($p),
            'texto' => EnvioAOtroLugar::resumen($p) . ' Ya no está en nuestra oficina. Para recogerlo allá, comuníquese con su vendedor'
                . ($p->enviado_con ? ' o con ' . $p->enviado_con : '') . '.',
            'pasos' => [
                self::recibido($p),
                self::paso(EnvioAOtroLugar::etiqueta($p), $p->enviado_el ? self::cuando($p->enviado_el, conHora: false) : null, 'hecho'),
            ],
        ];
    }

    /** Viaja a la oficina donde se recoge (App\Services\Traslados): que no vaya todavía. */
    private static function enCamino(Package $p): array
    {
        $oficina = trim((string) $p->sucursal?->nombre);

        return [
            'clave' => 'en_camino',
            'titulo' => Traslados::enCaminoA($p),
            'texto' => 'Todavía no puede recogerlo: lo estamos llevando a nuestra oficina' . ($oficina !== '' ? " de {$oficina}" : '') . '. Le avisaremos por WhatsApp apenas llegue.',
            'pasos' => [
                self::recibido($p),
                self::paso(Traslados::enCaminoA($p), null, 'ahora'),
                self::paso('Listo para recoger', null, 'falta'),
                self::paso('Entregado', null, 'falta'),
            ],
            'actualizar' => self::SEGUNDOS_PREPARANDO,
        ];
    }

    private static function enOficina(Package $p): array
    {
        return [
            'clave' => 'oficina',
            'titulo' => 'Lo esperamos en la oficina',
            'texto' => 'Puede recogerlo con este número de paquete y su celular.',
            'pasos' => [
                self::recibido($p),
                self::paso('Listo para recoger', 'Desde el ' . self::cuando($p->enOficinaDesde(), conHora: false), 'ahora'),
                self::paso('Entregado', null, 'falta'),
            ],
            'oficina' => true,
        ];
    }

    /** $estado: el del mapa (EstadoDomicilio::enMapa), o el de la ubicación o la referencia que faltan. */
    private static function aDomicilio(Package $p, string $estado): array
    {
        $pago = ['Pago', null, 'ahora'];
        $camino = ['En camino', null, 'falta'];
        $diaDeEntrega = self::diaDeEntrega($p);

        [$clave, $titulo, $texto] = match ($estado) {
            'esperando_ubicacion' => ['ubicacion', 'Falta su ubicación',
                'Para llevárselo, comparta su ubicación por WhatsApp, en el chat donde pidió la entrega a domicilio.'],
            'esperando_referencia' => ['ubicacion', 'Falta una referencia',
                'Recibimos su ubicación. Escríbanos en el mismo chat de WhatsApp una referencia del lugar: casa de dos pisos, portón negro, frente a la tienda.'],
            'esperando_pago', 'vencido' => ['pago', 'Esperando su pago',
                'Le enviamos por WhatsApp el QR con el monto. Cuando pague, envíenos el comprobante por ese mismo chat.'],
            EstadoDomicilio::POR_CONFIRMAR => ['revisando', 'Revisando su pago',
                'Recibimos su comprobante. En cuanto confirmemos el pago, le avisamos por WhatsApp el día de la entrega.'],
            'programado' => ['programado', 'Pago confirmado',
                'Lo entregaremos' . ($diaDeEntrega ?? '') . ' en la dirección que nos indicó.'],
            'en_ruta' => ['en_ruta', 'En camino',
                self::repartidor($p)['nombre'] . ' lo está llevando a la dirección que nos indicó. Le pedimos estar pendiente.'],
            'no_estaba' => ['no_estaba', 'No lo encontramos',
                'Fuimos a la dirección y no pudimos entregarlo, así que el paquete volvió a nuestra oficina. Escríbanos por WhatsApp para coordinar.'],
            default => ['cobro', 'Preparando su entrega',
                'Pronto le enviaremos por WhatsApp el monto a pagar.'],
        };

        $pagado = in_array($estado, ['programado', 'en_ruta', 'no_estaba'], true);

        if ($pagado) {
            $pago = ['Pago confirmado', self::fecha($p->domicilio_pagado_at), 'hecho'];
        } else {
            $pago[1] = match ($clave) {
                'ubicacion' => 'Falta su ubicación',
                'pago' => 'Esperando su pago',
                'revisando' => 'Revisando su comprobante',
                default => 'Le enviaremos el monto',
            };
        }

        $camino = match ($estado) {
            // El día que se le confirmó al cliente, con el pago
            'programado' => ['En camino', $diaDeEntrega !== null ? ucfirst(ltrim(rtrim($diaDeEntrega, ','))) : null, 'falta'],
            'en_ruta' => ['En camino', $p->domicilio_en_ruta_at !== null ? 'Desde las ' . Carbon::parse($p->domicilio_en_ruta_at)->format('H:i') : 'Ahora', 'ahora'],
            'no_estaba' => ['No lo encontramos', 'Volvió a nuestra oficina', 'aviso'],
            default => $camino,
        };

        return [
            'clave' => $clave,
            'titulo' => $titulo,
            'texto' => $texto,
            'pasos' => [
                self::recibido($p),
                self::paso(...$pago),
                self::paso(...$camino),
                self::paso('Entregado', null, 'falta'),
            ],
            'repartidor' => $estado === 'en_ruta' ? self::repartidor($p) : null,
            'mapa' => $estado === 'en_ruta',
            'actualizar' => match ($clave) {
                'en_ruta' => self::SEGUNDOS_EN_RUTA,
                'no_estaba' => null,
                default => self::SEGUNDOS_PREPARANDO,
            },
        ];
    }

    /**
     * Quien lo lleva, como lo ve el cliente: el primer nombre de su cuenta y su celular (cada cuenta tiene el
     * suyo desde el 17 de noviembre). Un domicilio viejo puede tener solo el nombre anotado a mano.
     *
     * @return array{nombre: string, celular: ?string, llamar: ?string, whatsapp: ?string}
     */
    private static function repartidor(Package $p): array
    {
        $cuenta = $p->repartidor;
        $nombre = trim((string) ($cuenta?->name ?? $p->domicilio_repartidor));
        $primero = $nombre !== '' ? (preg_split('/\s+/u', $nombre)[0] ?? $nombre) : 'Nuestro repartidor';
        $celular = $cuenta?->celular;
        $digitos = Telefono::paraWhatsapp($celular);

        return [
            'nombre' => $primero,
            'celular' => $celular !== null ? Telefono::corto($celular) : null,
            'llamar' => $digitos !== null ? 'tel:+' . $digitos : null,
            'whatsapp' => $digitos !== null ? 'https://wa.me/' . $digitos : null,
        ];
    }

    private static function recibido(Package $p): array
    {
        // Uno que viajó se dejó en otra oficina: se dice en cuál
        $donde = $p->sucursal_origen_id !== null ? trim((string) $p->sucursalOrigen?->nombre) : '';

        return self::paso('Recibido en la oficina' . ($donde !== '' ? " de {$donde}" : ''), self::cuando($p->created_at), 'hecho');
    }

    private static function paso(string $titulo, ?string $detalle, string $estado): array
    {
        return ['titulo' => $titulo, 'detalle' => $detalle, 'estado' => $estado];
    }

    /**
     * El día de entrega como se le dijo al pagar (CobroDomicilio::diaDeEntrega): " el jueves 19 de noviembre",
     * o " hoy, jueves 19 de noviembre,". Null si no tiene día.
     */
    private static function diaDeEntrega(Package $p): ?string
    {
        $dia = CobroDomicilio::diaDeEntrega($p);

        return $dia !== '' ? $dia : null;
    }

    /** "11 de noviembre, 10:30" (con el año si no es el de hoy). */
    private static function cuando(CarbonInterface $fecha, bool $conHora = true): string
    {
        $local = Carbon::instance($fecha)->setTimezone(config('app.timezone'));

        return Domicilio::fechaLegible($local)
            . ($local->isCurrentYear() ? '' : ' de ' . $local->year)
            . ($conHora ? ', ' . $local->format('H:i') : '');
    }

    /** Como cuando(), para las columnas que no son fechas de Eloquent (se leen con Carbon::parse). */
    private static function fecha(mixed $valor): ?string
    {
        return $valor !== null && $valor !== '' ? self::cuando(Carbon::parse($valor)) : null;
    }
}
