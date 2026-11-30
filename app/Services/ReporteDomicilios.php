<?php

namespace App\Services;

use App\Models\Movimiento;
use App\Models\Package;
use App\Models\Recojo;
use App\Models\User;
use App\Support\Domicilio;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * El reporte de domicilios (parte 6 del plan; lo aprobó Franz el 18 de noviembre), para un período: cuántos se
 * entregaron, cuánto se cobró por domicilios, cuántos llegaron el día que se le dijo al cliente y cuántos
 * "no estaba"; por repartidor, por distancia, por día y en el mapa. Lo ven solo los administradores
 * (Permisos::VER_REPORTES), en App\Filament\Pages\ReporteDomicilios. Solo lee datos.
 */
final class ReporteDomicilios
{
    /** Desde cuándo se anota "No estaba" (antes solo quedaba el estado del paquete). */
    public const NO_ESTABA_DESDE = '2026-11-18';

    /** Como mucho, cuántos puntos van al mapa: los más nuevos. */
    public const MAXIMO_PUNTOS = 2000;

    /** Los domicilios entregados en el período, por el día en que se entregaron. */
    public static function entregados(Carbon $desde, Carbon $hasta): Builder
    {
        return Package::query()
            ->where('domicilio', true)
            ->where('estado', 'entregado')
            ->whereBetween('fecha_entrega', self::rango($desde, $hasta));
    }

    /**
     * Lo que entró por domicilios en el período, según la caja, con las devoluciones ya restadas (van en negativo).
     *
     * Sin los cobros anulados al borrar su paquete (30 de noviembre, lo pidió Franz): un paquete de prueba que se
     * borró y cuyo cobro se anuló con un ajuste no es plata que entró, aunque el ajuste no sea de tipo domicilio. Se
     * reconoce porque su paquete ya no existe y hay una anulación con el mismo código y el monto al revés, del mismo
     * día o después. Un paquete borrado sin esa anulación sigue contando: esa plata entró.
     */
    private static function cobradoPorDomicilios(Carbon $desde, Carbon $hasta): float
    {
        $cobros = Movimiento::query()
            ->entreFechas($desde->toDateString(), $hasta->toDateString())
            ->where('tipo', 'domicilio')
            ->get(['id', 'codigo', 'monto', 'fecha', 'package_id']);

        $anulados = self::anuladosAlBorrar($cobros);

        return round((float) $cobros->reject(fn (Movimiento $m): bool => isset($anulados[$m->id]))->sum('monto'), 2);
    }

    /**
     * De esos cobros, los de un paquete borrado que tienen su anulación. Cada anulación cuenta para un solo cobro.
     *
     * @param  Collection<int, Movimiento>  $cobros
     * @return array<int, true> id del movimiento => anulado
     */
    private static function anuladosAlBorrar(Collection $cobros): array
    {
        // Al borrar el paquete, su movimiento se queda sin él (nullOnDelete) pero con el código
        $sinPaquete = $cobros->filter(fn (Movimiento $m): bool => $m->package_id === null && filled($m->codigo) && (float) $m->monto > 0);

        if ($sinPaquete->isEmpty()) {
            return [];
        }

        $existen = Package::query()->whereIn('codigo', $sinPaquete->pluck('codigo')->unique()->values())->pluck('codigo')->flip();
        $borrados = $sinPaquete->reject(fn (Movimiento $m): bool => isset($existen[$m->codigo]));

        if ($borrados->isEmpty()) {
            return [];
        }

        $anulaciones = Movimiento::query()
            ->where('tipo', '!=', 'domicilio')
            ->where('monto', '<', 0)
            ->whereIn('codigo', $borrados->pluck('codigo')->unique()->values())
            ->orderBy('fecha')
            ->get(['id', 'codigo', 'monto', 'fecha'])
            ->groupBy('codigo');

        $anulados = [];

        foreach ($borrados->sortBy('fecha') as $cobro) {
            $lista = $anulaciones->get($cobro->codigo, collect());
            $cual = $lista->search(fn (Movimiento $a): bool => abs((float) $a->monto + (float) $cobro->monto) < 0.005
                && $a->fecha->gte($cobro->fecha));

            if ($cual !== false) {
                $anulados[$cobro->id] = true;
                $anulaciones->put($cobro->codigo, $lista->forget($cual));
            }
        }

        return $anulados;
    }

    /**
     * Los números de arriba. "cobrado" es lo de la caja: lo que entró por domicilios en el período, sin el
     * almacenaje, con las devoluciones ya restadas (van en negativo) y sin los cobros anulados al borrar su paquete. "a_tiempo": los entregados el día que se le
     * dijo al cliente, o antes, de los que tenían día ("con_dia").
     *
     * @return array{entregados: int, cobrado: float, con_dia: int, a_tiempo: int, no_estaba: int}
     */
    public static function resumen(Carbon $desde, Carbon $hasta): array
    {
        $entregados = self::entregados($desde, $hasta)->get(['id', 'fecha_entrega', 'domicilio_fecha']);
        $conDia = $entregados->filter(fn (Package $p): bool => $p->domicilio_fecha !== null);

        return [
            'entregados' => $entregados->count(),
            'cobrado' => self::cobradoPorDomicilios($desde, $hasta),
            'con_dia' => $conDia->count(),
            'a_tiempo' => $conDia
                ->filter(fn (Package $p): bool => $p->fecha_entrega->toDateString() <= $p->domicilio_fecha->toDateString())
                ->count(),
            'no_estaba' => self::noEstaba($desde, $hasta)->count(),
        ];
    }

    /**
     * Por repartidor: quién lo entregó, quién marcó "No estaba" y quién recogió los paquetes de un vendedor, con
     * lo cobrado de sus entregas (el domicilio de cada una, sin el almacenaje). Los que más entregaron, primero.
     *
     * @return Collection<int, array{usuario: string, entregas: int, no_estaba: int, recojos: int, cobrado: float}>
     */
    public static function porRepartidor(Carbon $desde, Carbon $hasta): Collection
    {
        $entregas = self::entregados($desde, $hasta)->toBase()
            ->selectRaw('entregado_por as usuario, COUNT(*) as n, SUM(domicilio_monto) as monto')
            ->groupBy('entregado_por')
            ->get()
            ->keyBy(fn (object $fila): int => (int) $fila->usuario);

        $noEstaba = self::contarPor(self::noEstaba($desde, $hasta), 'domicilio_no_estaba_por');
        $recojos = self::contarPor(self::recogidos($desde, $hasta), 'recogido_por');

        // Sin quién (algo anotado antes de que se guardara), en una fila aparte: el número 0
        $ids = collect([$entregas->keys(), $noEstaba->keys(), $recojos->keys()])->flatten()->unique()->values();
        $nombres = User::query()->whereIn('id', $ids->filter()->all())->pluck('name', 'id');

        return $ids
            ->map(fn (int $id): array => [
                'usuario' => $id === 0 ? 'Sin anotar' : ($nombres[$id] ?? 'Cuenta ' . $id),
                'entregas' => (int) ($entregas->get($id)?->n ?? 0),
                'no_estaba' => (int) $noEstaba->get($id, 0),
                'recojos' => (int) $recojos->get($id, 0),
                'cobrado' => round((float) ($entregas->get($id)?->monto ?? 0), 2),
            ])
            ->sortBy([['entregas', 'desc'], ['recojos', 'desc'], ['usuario', 'asc']])
            ->values();
    }

    /**
     * Cuántos por distancia, con los tramos de la tarifa de ahora (Zonas y precios): "Hasta 4 km", "De 4 a 8 km"…,
     * y aparte los que quedaron más lejos y los que no tienen ubicación (solo si hay). La distancia es la por
     * calle si ya está calculada; si no, la estimada (línea recta por el factor de calle), como en el mapa. Con lo
     * cobrado de cada grupo (el domicilio, sin el almacenaje).
     *
     * @return array<int, array{tramo: string, entregas: int, cobrado: float}>
     */
    public static function porDistancia(Carbon $desde, Carbon $hasta): array
    {
        $config = TarifaDomicilio::config();
        $filas = [];
        $indice = [];
        $desdeKm = 0.0;

        foreach (TarifaDomicilio::tramos($config) as $t) {
            $indice[(string) $t['hasta_km']] = count($filas);
            $filas[] = [
                'tramo' => ($desdeKm == 0.0 ? 'Hasta ' : 'De ' . TarifaDomicilio::km($desdeKm) . ' a ') . TarifaDomicilio::km($t['hasta_km']) . ' km',
                'entregas' => 0,
                'cobrado' => 0.0,
            ];
            $desdeKm = $t['hasta_km'];
        }

        $lejos = ['tramo' => 'Más de ' . TarifaDomicilio::km($desdeKm) . ' km', 'entregas' => 0, 'cobrado' => 0.0];
        $sinUbicacion = ['tramo' => 'Sin ubicación', 'entregas' => 0, 'cobrado' => 0.0];

        $paquetes = self::entregados($desde, $hasta)->get(['id', 'domicilio_lat', 'domicilio_lng', 'domicilio_monto']);
        $ubicados = $paquetes->filter(fn (Package $p): bool => $p->domicilio_lat !== null && $p->domicilio_lng !== null);
        $rutas = RutaPorCalle::guardadas($ubicados->map(fn (Package $p): array => [(float) $p->domicilio_lat, (float) $p->domicilio_lng])->values()->all());

        foreach ($paquetes as $p) {
            $monto = (float) $p->domicilio_monto;

            if ($p->domicilio_lat === null || $p->domicilio_lng === null) {
                $sinUbicacion['entregas']++;
                $sinUbicacion['cobrado'] += $monto;

                continue;
            }

            $lat = (float) $p->domicilio_lat;
            $lng = (float) $p->domicilio_lng;
            $km = $rutas[RutaPorCalle::clave($lat, $lng)]['km'] ?? round(TarifaDomicilio::distanciaKm($lat, $lng) * $config['factor_calle'], 2);
            $tramo = TarifaDomicilio::tramo($km, $config);

            if ($tramo === null) {
                $lejos['entregas']++;
                $lejos['cobrado'] += $monto;

                continue;
            }

            $i = $indice[(string) $tramo['hasta_km']];
            $filas[$i]['entregas']++;
            $filas[$i]['cobrado'] += $monto;
        }

        $filas = array_merge($filas, $lejos['entregas'] > 0 ? [$lejos] : [], $sinUbicacion['entregas'] > 0 ? [$sinUbicacion] : []);

        return array_map(function (array $f): array {
            $f['cobrado'] = round($f['cobrado'], 2);

            return $f;
        }, $filas);
    }

    /**
     * Entregas por día: 'Y-m-d' => cuántas.
     *
     * @return Collection<string, int>
     */
    public static function entregasPorDia(Carbon $desde, Carbon $hasta): Collection
    {
        return self::entregados($desde, $hasta)->toBase()
            ->selectRaw('DATE(fecha_entrega) as dia, COUNT(*) as n')
            ->groupBy('dia')
            ->pluck('n', 'dia')
            ->map(fn ($n): int => (int) $n);
    }

    /**
     * "No estaba" por día: 'Y-m-d' => cuántos.
     *
     * @return Collection<string, int>
     */
    public static function noEstabaPorDia(Carbon $desde, Carbon $hasta): Collection
    {
        return self::noEstaba($desde, $hasta)->toBase()
            ->selectRaw('DATE(domicilio_no_estaba_at) as dia, COUNT(*) as n')
            ->groupBy('dia')
            ->pluck('n', 'dia')
            ->map(fn ($n): int => (int) $n);
    }

    /**
     * Para el mapa: dónde pidieron cada domicilio entregado en el período (la ubicación que mandó el cliente). Sin
     * nombres ni celulares: el número del paquete, el día y el monto.
     *
     * @return array<int, array{lat: float, lng: float, titulo: string}>
     */
    public static function puntos(Carbon $desde, Carbon $hasta): array
    {
        return self::entregados($desde, $hasta)
            ->whereNotNull('domicilio_lat')
            ->whereNotNull('domicilio_lng')
            ->orderByDesc('fecha_entrega')
            ->limit(self::MAXIMO_PUNTOS)
            ->get(['codigo', 'domicilio_lat', 'domicilio_lng', 'domicilio_monto', 'fecha_entrega'])
            ->map(fn (Package $p): array => [
                'lat' => (float) $p->domicilio_lat,
                'lng' => (float) $p->domicilio_lng,
                'titulo' => $p->codigo . ' · ' . Domicilio::fechaLegible($p->fecha_entrega)
                    . ($p->domicilio_monto !== null ? ' · ' . CobroDomicilio::bs((float) $p->domicilio_monto) : ''),
            ])
            ->values()
            ->all();
    }

    /** ¿El período empieza antes de que se anotara "No estaba"? Entonces los de antes no están contados. */
    public static function noEstabaIncompleto(Carbon $desde): bool
    {
        return $desde->lt(Carbon::parse(self::NO_ESTABA_DESDE)->startOfDay());
    }

    private static function noEstaba(Carbon $desde, Carbon $hasta): Builder
    {
        return Package::query()->whereBetween('domicilio_no_estaba_at', self::rango($desde, $hasta));
    }

    private static function recogidos(Carbon $desde, Carbon $hasta): Builder
    {
        return Recojo::query()->where('estado', 'recogido')->whereBetween('recogido_at', self::rango($desde, $hasta));
    }

    /**
     * Cuántos por cuenta: id => cuántos. Sin cuenta (null), el 0.
     *
     * @return Collection<int, int>
     */
    private static function contarPor(Builder $consulta, string $columna): Collection
    {
        return $consulta->toBase()
            ->selectRaw($columna . ' as usuario, COUNT(*) as n')
            ->groupBy($columna)
            ->get()
            ->mapWithKeys(fn (object $fila): array => [(int) $fila->usuario => (int) $fila->n]);
    }

    /**
     * El período entero: desde el primer minuto del primer día hasta el último del último.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private static function rango(Carbon $desde, Carbon $hasta): array
    {
        return [$desde->copy()->startOfDay(), $hasta->copy()->endOfDay()];
    }
}
