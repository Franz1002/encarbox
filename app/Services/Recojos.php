<?php

namespace App\Services;

use App\Models\Recojo;
use App\Models\User;
use App\Models\Vendedor;
use App\Support\Permisos;
use App\Support\Ruta;
use App\Support\Telefono;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Los recojos (parte 5 del plan; lo aprobó Franz el 18 de noviembre): ir a buscar los paquetes de un vendedor. Se
 * programan en Vendedores con el día y quién va, y salen como paradas en Mi ruta y en el Mapa de domicilios, en la
 * misma ruta que las entregas (ordenadas por cercanía), con su botón "Recogido".
 *
 * La ubicación es del vendedor y se guarda una sola vez. No es obligatoria (lo pidió Franz): si falta, se coordina
 * por WhatsApp y se marca después, en Vendedores ("Ubicación", pegando el enlace de Google Maps) o en el Mapa de
 * domicilios ("Ubicar en el mapa"). Un vendedor tiene como mucho un recojo pendiente.
 */
final class Recojos
{
    /** Cómo se ven en el mapa, como los estados del domicilio: clave => [etiqueta, color, hueco]. */
    public const ESTADOS = [
        'recojo' => ['Por recoger', '#db2777', false],
        'recogido' => ['Recogido', '#059669', false],
    ];

    /** Para el mapa: [['clave' => 'recojo', 'etiqueta' => 'Por recoger', 'color' => '#db2777', 'hueco' => false], ...] */
    public static function paraMapa(): array
    {
        return collect(self::ESTADOS)
            ->map(fn (array $e, string $clave) => ['clave' => $clave, 'etiqueta' => $e[0], 'color' => $e[1], 'hueco' => $e[2]])
            ->values()
            ->all();
    }

    /** Lo que falta recogerle, si hay. */
    public static function pendiente(Vendedor $vendedor): ?Recojo
    {
        return $vendedor->recojoPendiente()->first();
    }

    /**
     * Programa su recojo para ese día y con esa persona, o cambia el que ya tenía pendiente: un vendedor tiene
     * como mucho uno.
     */
    public static function programar(Vendedor $vendedor, string $fecha, int $repartidorId, ?string $nota, User $quien): Recojo
    {
        $recojo = self::pendiente($vendedor) ?? new Recojo(['vendedor_id' => $vendedor->getKey(), 'programado_por' => $quien->getKey()]);

        $recojo->fill([
            'fecha' => $fecha,
            'repartidor_id' => $repartidorId,
            'nota' => filled($nota) ? mb_substr(trim((string) $nota), 0, 255) : null,
        ])->save();

        return $recojo;
    }

    /** Lo suspende. Revisa y cambia en una sola consulta: false si ya no estaba pendiente. */
    public static function cancelar(Recojo $recojo): bool
    {
        $cambiados = Recojo::query()->whereKey($recojo->getKey())->where('estado', 'pendiente')->update(['estado' => 'cancelado']);
        $recojo->refresh();

        return $cambiados > 0;
    }

    /** "Recogido": quién y cuándo. Si dos lo tocan a la vez, cuenta una vez. False si ya no estaba pendiente. */
    public static function recoger(Recojo $recojo, User $quien): bool
    {
        $cambiados = Recojo::query()
            ->whereKey($recojo->getKey())
            ->where('estado', 'pendiente')
            ->update(['estado' => 'recogido', 'recogido_at' => now(), 'recogido_por' => $quien->getKey()]);

        $recojo->refresh();

        return $cambiados > 0;
    }

    /** ¿Puede marcarlo como recogido? Quien va, si reparte, y el administrador. Caja no reparte. */
    public static function puedeRecoger(Recojo $recojo, ?User $usuario = null): bool
    {
        $usuario ??= auth()->user();

        if (! $usuario instanceof User || ! Permisos::puede(Permisos::REPARTIR, $usuario)) {
            return false;
        }

        return Permisos::esAdmin($usuario) || (int) $recojo->repartidor_id === (int) $usuario->getKey();
    }

    /** Los límites del mapa para ubicar, los mismos que para un domicilio (MapaDomicilios::ubicar). */
    public static function enCochabamba(float $lat, float $lng): bool
    {
        return $lat > -18.0 && $lat < -16.9 && $lng > -66.7 && $lng < -65.6;
    }

    /**
     * Las coordenadas de lo que se pegó: un enlace de Google Maps (también el que abre WhatsApp Web al tocar una
     * ubicación), "geo:…" o los dos números. Null si no trae coordenadas (un enlace corto, maps.app.goo.gl, no
     * las trae) o si quedan fuera de Cochabamba.
     *
     * @return array{lat: float, lng: float}|null
     */
    public static function ubicacionDe(?string $texto): ?array
    {
        $texto = urldecode(trim((string) $texto));

        if (preg_match('/(-?\d{1,2}\.\d{2,})\s*,\s*(-?\d{1,3}\.\d{2,})/', $texto, $numeros) !== 1) {
            return null;
        }

        $lat = (float) $numeros[1];
        $lng = (float) $numeros[2];

        return self::enCochabamba($lat, $lng) ? ['lat' => round($lat, 7), 'lng' => round($lng, 7)] : null;
    }

    /** Guarda dónde recogerle (y la dirección escrita, si llega). Queda para los siguientes recojos. */
    public static function guardarUbicacion(Vendedor $vendedor, ?array $ubicacion, ?string $direccion = null): void
    {
        $datos = [];

        if ($ubicacion !== null) {
            $datos['lat'] = $ubicacion['lat'];
            $datos['lng'] = $ubicacion['lng'];
        }

        if (filled($direccion)) {
            $datos['direccion'] = mb_substr(trim((string) $direccion), 0, 255);
        }

        if ($datos !== []) {
            $vendedor->forceFill($datos)->save();
        }
    }

    /**
     * Los recojos de un día, con la misma regla que las entregas del mapa: lo pendiente, el día que tiene; mirando
     * hoy, también lo que quedó de días anteriores. Lo recogido, el día que se recogió. Lo cancelado, nunca.
     * $repartidor: "" (todos), "sin" o el número de la cuenta, como el filtro del mapa.
     */
    public static function delDia(string $fecha, ?string $repartidor = null): Collection
    {
        $hoy = now()->toDateString();

        return Recojo::query()
            ->with(['vendedor', 'repartidor:id,name'])
            ->where(function (Builder $q) use ($fecha, $hoy) {
                $q->where(fn (Builder $q) => $q->where('estado', 'recogido')->whereDate('recogido_at', $fecha))
                    ->orWhere(function (Builder $q) use ($fecha, $hoy) {
                        $q->where('estado', 'pendiente')->where(function (Builder $q) use ($fecha, $hoy) {
                            $q->whereDate('fecha', $fecha);

                            if ($fecha === $hoy) {
                                $q->orWhereDate('fecha', '<', $hoy);
                            }
                        });
                    });
            })
            ->when($repartidor === 'sin', fn (Builder $q) => $q->whereNull('repartidor_id'))
            ->when(ctype_digit((string) $repartidor), fn (Builder $q) => $q->where('repartidor_id', (int) $repartidor))
            ->orderBy('id')
            ->limit(100)
            ->get();
    }

    /** Cuántos recojos pendientes tiene alguien para ese día (el botón "Mañana" de Mi ruta los cuenta). */
    public static function cuantos(string $fecha, int $usuario): int
    {
        return Recojo::query()
            ->where('estado', 'pendiente')
            ->where('repartidor_id', $usuario)
            ->whereDate('fecha', $fecha)
            ->count();
    }

    /**
     * Un recojo como parada del mapa y de Mi ruta, con los mismos datos que un domicilio (MapaDomicilios::datosPaquete)
     * para que las páginas lo traten igual. Su número es "r" y el del recojo, para no chocar con los paquetes.
     */
    public static function paraParada(Recojo $recojo): array
    {
        $vendedor = $recojo->vendedor;
        $ubicado = $vendedor->tieneUbicacion();
        $oficina = config('encarbox.oficina');
        $pendiente = $recojo->estado === 'pendiente';
        $whatsapp = Telefono::paraWhatsapp($vendedor->telefono);

        return [
            'id' => 'r' . $recojo->getKey(),
            'recojo' => (int) $recojo->getKey(),
            'tipo' => 'recojo',
            'codigo' => 'Recojo',
            'nombre' => $vendedor->nombre,
            'telefono' => Telefono::corto($vendedor->telefono),
            'llamar' => $vendedor->telefono ? 'tel:' . $vendedor->telefono : null,
            'whatsapp' => $whatsapp !== null ? 'https://wa.me/' . $whatsapp : null,
            'direccion' => $vendedor->direccion,
            'nota' => PedirRecojo::paraQuienVa($recojo),
            'lat' => $ubicado ? (float) $vendedor->lat : null,
            'lng' => $ubicado ? (float) $vendedor->lng : null,
            'km' => $ubicado && $oficina ? round(Ruta::km([$oficina['lat'], $oficina['lng']], [(float) $vendedor->lat, (float) $vendedor->lng]), 2) : null,
            'km_calle' => null,
            // Un recojo no espera en ningún casillero (los datos de una entrega, vacíos: mira datosPaquete())
            'casillero' => null,
            'talon' => null,
            'monto' => null,
            'sugerido' => null,
            'promocion' => null,
            'promocion_cobro' => null,
            'estado' => $pendiente ? 'recojo' : 'recogido',
            // Junto a lo que hay que entregar
            'orden' => 1,
            'sin_fecha' => false,
            'tocado_hoy' => $recojo->updated_at?->isToday() ?? false,
            'repartidor' => $recojo->repartidor?->name,
            'repartidor_id' => $recojo->repartidor_id !== null ? (int) $recojo->repartidor_id : null,
            'entregado' => null,
            'recogido' => $recojo->recogido_at?->format('H:i'),
            'atrasado' => $pendiente && Carbon::parse($recojo->fecha)->lt(today()),
            'lugar' => null,
            'llegar' => $ubicado ? 'https://www.google.com/maps/dir/?api=1&destination=' . $vendedor->lat . ',' . $vendedor->lng : null,
            // Lo que se puede hacer con él, según quién mira
            'recoger' => $pendiente && self::puedeRecoger($recojo),
            'asignar' => $pendiente && Permisos::puede(Permisos::REGISTRAR),
            'entregar' => null,
            'entregar_texto' => null,
            'no_estaba' => false,
            // Lo del cobro de un domicilio no aplica
            'aviso_cliente' => null,
            'cobro' => null,
            'cobro_alerta' => null,
            'cobro_alerta_texto' => null,
            'cobrar' => false,
            'cobrar_texto' => '',
            'confirmar' => false,
            'quitar' => false,
            'cobro_whatsapp' => null,
            'qr' => null,
            'envio' => null,
            'envio_alerta' => false,
            'cobro_enviado' => false,
            'cobro_auto' => false,
            'cobro_auto_falta' => null,
            'comprobante' => null,
            'comprobante_url' => null,
            'ver' => null,
            // Un recojo no es un paquete: no lleva "Anotar incidencia"
            'incidencia' => false,
        ];
    }

    /** "Hoy, con Juan Pérez", "Jueves 19 de noviembre, con Juan Pérez" o "Atrasado: era el martes 17…, sin nadie asignado". */
    public static function texto(Recojo $recojo): string
    {
        $quien = $recojo->repartidor?->name;

        return self::cuando($recojo) . (filled($quien) ? ', con ' . $quien : ', sin nadie asignado');
    }

    /** El día, para la columna de Vendedores: "Hoy", "Jueves 19 de noviembre" o "Atrasado: era el martes 17 de noviembre". */
    public static function cuando(Recojo $recojo): string
    {
        $fecha = Carbon::parse($recojo->fecha);
        $dia = $fecha->locale('es')->isoFormat('dddd D [de] MMMM');

        return match (true) {
            $fecha->isToday() => 'Hoy',
            $fecha->lt(today()) => 'Atrasado: era el ' . $dia,
            default => ucfirst($dia),
        };
    }

    /** Debajo del día, en Vendedores: "Con Juan Pérez" o "Sin nadie asignado". */
    public static function quienVa(Recojo $recojo): string
    {
        $quien = $recojo->repartidor?->name;

        return filled($quien) ? 'Con ' . $quien : 'Sin nadie asignado';
    }
}
