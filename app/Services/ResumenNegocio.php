<?php

namespace App\Services;

use App\Models\CierreCaja;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ResumenNegocio
{
    /** Ingresos del libro de caja en el período, por tipo y por método. */
    public static function ingresos(Carbon $desde, Carbon $hasta): array
    {
        $filas = Movimiento::query()
            ->entreFechas($desde->toDateString(), $hasta->toDateString())
            ->selectRaw('tipo, metodo, COUNT(*) as n, SUM(monto) as total')
            ->groupBy('tipo', 'metodo')
            ->get();

        $r = [
            'total' => 0.0,
            'efectivo' => 0.0,
            'qr' => 0.0,
            'n' => 0,
            'registro' => 0.0,
            'recargo' => 0.0,
            'domicilio' => 0.0,
            'ajuste' => 0.0,
        ];

        foreach ($filas as $fila) {
            $monto = round((float) $fila->total, 2);

            $r['total'] += $monto;
            $r['n'] += (int) $fila->n;

            if (isset($r[$fila->tipo])) {
                $r[$fila->tipo] += $monto;
            }

            if (in_array($fila->metodo, ['efectivo', 'qr'], true)) {
                $r[$fila->metodo] += $monto;
            }
        }

        return array_map(fn($valor) => is_float($valor) ? round($valor, 2) : $valor, $r);
    }

    /** Ingresos por día y tipo: dia => filas. */
    public static function ingresosPorDia(Carbon $desde, Carbon $hasta): Collection
    {
        return Movimiento::query()
            ->entreFechas($desde->toDateString(), $hasta->toDateString())
            ->selectRaw('DATE(fecha) as dia, tipo, SUM(monto) as total')
            ->groupBy('dia', 'tipo')
            ->get()
            ->groupBy('dia');
    }

    public static function recibidosPorDia(Carbon $desde, Carbon $hasta): Collection
    {
        return Package::query()
            ->entreFechas($desde->toDateString(), $hasta->toDateString())
            ->selectRaw('DATE(created_at) as dia, COUNT(*) as n')
            ->groupBy('dia')
            ->pluck('n', 'dia');
    }

    public static function entregadosPorDia(Carbon $desde, Carbon $hasta): Collection
    {
        return Package::query()
            ->where('estado', 'entregado')
            ->whereBetween('fecha_entrega', [$desde->copy()->startOfDay(), $hasta->copy()->endOfDay()])
            ->selectRaw('DATE(fecha_entrega) as dia, COUNT(*) as n')
            ->groupBy('dia')
            ->pluck('n', 'dia');
    }

    public static function operacion(Carbon $desde, Carbon $hasta): array
    {
        $entregados = Package::query()
            ->where('estado', 'entregado')
            ->whereBetween('fecha_entrega', [$desde->copy()->startOfDay(), $hasta->copy()->endOfDay()]);

        return [
            'recibidos' => Package::query()->entreFechas($desde->toDateString(), $hasta->toDateString())->count(),
            'entregados' => (clone $entregados)->count(),
            'domicilios' => (clone $entregados)->where('domicilio', true)->count(),
            'permanencia' => (clone $entregados)->avg('dias_almacenaje'),
        ];
    }

    /** Paquetes que están ahora en custodia, por antigüedad y con el recargo acumulado por cobrar. */
    public static function custodia(): array
    {
        $periodo = max(1, (int) config('encarbox.periodo_dias'));

        $pendientes = Package::query()
            ->where('estado', 'pendiente')
            ->get(['id', 'codigo', 'destinatario_nombre', 'ubicacion', 'costo_almacenaje', 'created_at', 'fecha_entrega']);

        $tramos = [
            ['etiqueta' => "0 a {$periodo} días", 'n' => 0],
            ['etiqueta' => ($periodo + 1) . ' a ' . ($periodo * 2) . ' días', 'n' => 0],
            ['etiqueta' => (($periodo * 2) + 1) . ' a ' . ($periodo * 3) . ' días', 'n' => 0],
            ['etiqueta' => 'Más de ' . ($periodo * 3) . ' días', 'n' => 0],
        ];

        $recargo = 0.0;
        $viejos = 0;

        foreach ($pendientes as $paquete) {
            $dias = $paquete->diasAlmacenaje();
            $indice = min(3, max(0, (int) ceil($dias / $periodo) - 1));

            $tramos[$indice]['n']++;
            $recargo += $paquete->almacenajeTotal();

            if ($indice === 3) {
                $viejos++;
            }
        }

        $masViejos = $pendientes
            ->sortByDesc(fn($p) => $p->diasAlmacenaje())
            ->take(5)
            ->map(fn($p) => [
                'codigo' => $p->codigo,
                'destinatario' => $p->destinatario_nombre,
                'casillero' => $p->ubicacion,
                'dias' => $p->diasAlmacenaje(),
                'recargo' => $p->almacenajeTotal(),
            ])
            ->values();

        return [
            'total' => $pendientes->count(),
            'tramos' => $tramos,
            'viejos' => $viejos,
            'dias_viejos' => $periodo * 3,
            'recargo_por_cobrar' => round($recargo, 2),
            'mas_viejos' => $masViejos,
        ];
    }

    /** Cuánto cobró, registró y entregó cada usuario en el período. */
    public static function ranking(Carbon $desde, Carbon $hasta): Collection
    {
        $d = $desde->toDateString();
        $h = $hasta->toDateString();

        $cobros = Movimiento::query()
            ->entreFechas($d, $h)
            ->selectRaw('user_id, SUM(monto) as total')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $registrados = Package::query()
            ->entreFechas($d, $h)
            ->selectRaw('registrado_por, COUNT(*) as n')
            ->groupBy('registrado_por')
            ->pluck('n', 'registrado_por');

        $entregas = Package::query()
            ->where('estado', 'entregado')
            ->whereBetween('fecha_entrega', [$desde->copy()->startOfDay(), $hasta->copy()->endOfDay()])
            ->selectRaw('entregado_por, COUNT(*) as n')
            ->groupBy('entregado_por')
            ->pluck('n', 'entregado_por');

        $ids = collect([$cobros->keys(), $registrados->keys(), $entregas->keys()])
            ->flatten()
            ->filter()
            ->unique()
            ->values();

        $nombres = User::whereIn('id', $ids)->pluck('name', 'id');

        return $ids
            ->map(fn($id) => [
                'usuario' => $nombres->get($id, 'Usuario #' . $id),
                'cobrado' => round((float) ($cobros->get($id)?->total ?? 0), 2),
                'registrados' => (int) $registrados->get($id, 0),
                'entregas' => (int) $entregas->get($id, 0),
            ])
            ->sortByDesc('cobrado')
            ->values();
    }

    public static function topRemitentes(Carbon $desde, Carbon $hasta, int $limite = 5): Collection
    {
        return Package::query()
            ->entreFechas($desde->toDateString(), $hasta->toDateString())
            ->selectRaw('remitente_telefono, MAX(remitente_nombre) as nombre, COUNT(*) as paquetes, SUM(costo_almacenaje) as costo')
            ->groupBy('remitente_telefono')
            ->orderByDesc('paquetes')
            ->orderByDesc('costo')
            ->limit($limite)
            ->get();
    }

    /** Cosas que conviene revisar: caja sin cerrar, montos modificados, diferencias de caja. */
    public static function atencion(Carbon $desde, Carbon $hasta): array
    {
        $d = $desde->toDateString();
        $h = $hasta->toDateString();

        $sinCerrar = Movimiento::query()->where('id', '>', (int) CierreCaja::max('hasta_id'));

        $cierres = CierreCaja::query()
            ->whereBetween('created_at', [$desde->copy()->startOfDay(), $hasta->copy()->endOfDay()])
            ->where('diferencia', '!=', 0);

        return [
            'sin_cerrar_n' => (clone $sinCerrar)->count(),
            'sin_cerrar_desde' => (clone $sinCerrar)->min('fecha'),
            'sin_cerrar_efectivo' => round((float) (clone $sinCerrar)->where('metodo', 'efectivo')->sum('monto'), 2),
            'modificados' => Movimiento::query()->entreFechas($d, $h)->where('modificado', true)->count(),
            'ajustes' => Movimiento::query()->entreFechas($d, $h)->where('tipo', 'ajuste')->count(),
            'cierres_con_diferencia' => (clone $cierres)->count(),
            'diferencia_total' => round((float) (clone $cierres)->sum('diferencia'), 2),
        ];
    }

    /** Texto, ícono y color para comparar un valor con el del período anterior. */
    public static function variacion(float|int $actual, float|int $anterior): array
    {
        if ($anterior == 0) {
            return [
                'texto' => $actual > 0 ? 'Sin datos en el período anterior' : 'Sin movimiento',
                'icono' => 'heroicon-m-minus',
                'color' => 'gray',
            ];
        }

        $porcentaje = (int) round((($actual - $anterior) / $anterior) * 100);

        return [
            'texto' => ($porcentaje > 0 ? "+{$porcentaje}%" : "{$porcentaje}%") . ' vs. período anterior',
            'icono' => $porcentaje >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down',
            'color' => $porcentaje > 0 ? 'success' : ($porcentaje < 0 ? 'danger' : 'gray'),
        ];
    }
}