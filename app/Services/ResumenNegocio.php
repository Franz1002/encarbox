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
    /** Ingresos del libro de caja en el período, por tipo y por método (las correcciones, en el día del cobro). */
    public static function ingresos(Carbon $desde, Carbon $hasta): array
    {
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

        foreach (self::movimientosDelPeriodo($desde, $hasta) as $m) {
            $monto = (float) $m['monto'];

            $r['total'] += $monto;
            $r['n']++;

            if (isset($r[$m['tipo']])) {
                $r[$m['tipo']] += $monto;
            }

            if (in_array($m['metodo'], ['efectivo', 'qr'], true)) {
                $r[$m['metodo']] += $monto;
            }
        }

        return array_map(fn($valor) => is_float($valor) ? round($valor, 2) : $valor, $r);
    }

    /** Ingresos por día y tipo: dia => filas (tipo, total). Las correcciones, en el día del cobro. */
    public static function ingresosPorDia(Carbon $desde, Carbon $hasta): Collection
    {
        return self::movimientosDelPeriodo($desde, $hasta)
            ->groupBy('dia')
            ->map(fn (Collection $delDia) => $delDia->groupBy('tipo')
                ->map(fn (Collection $filas, string $tipo) => ['tipo' => $tipo, 'total' => round((float) $filas->sum('monto'), 2)])
                ->values());
    }

    /**
     * Los movimientos del libro de caja que el «Resumen del negocio» cuenta en el período, con el día en que cuentan.
     *
     * Una corrección (un ajuste de un paquete) cuenta en el día del cobro que corrige, el último de ese paquete hasta
     * el ajuste, y no en el día en que se hizo (25 de noviembre, a pedido de Franz). Así, un cobro anotado en efectivo
     * que fue por QR y se corrige con «Ajustar cobro» queda bien en su día, y la anulación de los cobros de un registro
     * borrado (el del 24 de noviembre, anulado el 25) deja en cero el día de esos cobros sin restarle al día siguiente.
     * El libro de caja, el cierre y el informe del contador no cambian: ahí cada ajuste va con su fecha de verdad.
     * Los paquetes se buscan por su código, que el movimiento guarda aunque el paquete se haya borrado. Un ajuste sin
     * código, o sin un cobro de su paquete antes, cuenta en su propio día.
     *
     * @return Collection<int, array{tipo: string, metodo: ?string, monto: float, user_id: ?int, dia: string}>
     */
    private static function movimientosDelPeriodo(Carbon $desde, Carbon $hasta): Collection
    {
        $inicio = $desde->copy()->startOfDay();
        $fin = $hasta->copy()->endOfDay();
        $fila = fn (Movimiento $m, $dia): array => [
            'tipo' => (string) $m->tipo,
            'metodo' => $m->metodo,
            'monto' => (float) $m->monto,
            'user_id' => $m->user_id,
            'dia' => Carbon::parse($dia)->toDateString(),
        ];
        $esCorreccion = fn ($q) => $q->where('tipo', 'ajuste')->whereNotNull('codigo')->where('codigo', '!=', '');

        // Lo que no es una corrección de un paquete: en su día, como siempre. Sin las salidas (los gastos y retiros, V4
        // parte 4c): no son ingresos, y restarlas de lo cobrado confundía
        $filas = Movimiento::query()
            ->whereBetween('fecha', [$inicio, $fin])
            ->whereNotIn('tipo', Movimiento::SALIDAS)
            ->whereNot($esCorreccion)
            ->get(['tipo', 'metodo', 'monto', 'user_id', 'fecha'])
            ->map(fn (Movimiento $m) => $fila($m, $m->fecha));

        // Las correcciones: una nunca es anterior al cobro que corrige, así que en el período solo pueden caer las
        // hechas desde su primer día
        $correcciones = Movimiento::query()
            ->where($esCorreccion)
            ->where('fecha', '>=', $inicio)
            ->orderBy('fecha')
            ->get(['tipo', 'metodo', 'monto', 'user_id', 'fecha', 'codigo']);

        if ($correcciones->isEmpty()) {
            return $filas->values();
        }

        $cobros = Movimiento::query()
            ->where('tipo', '!=', 'ajuste')
            ->whereIn('codigo', $correcciones->pluck('codigo')->unique()->values())
            ->where('fecha', '<=', $correcciones->max('fecha'))
            ->orderBy('fecha')
            ->get(['codigo', 'fecha'])
            ->groupBy('codigo');

        foreach ($correcciones as $ajuste) {
            $cobro = $cobros->get($ajuste->codigo)?->filter(fn (Movimiento $c) => $c->fecha->lte($ajuste->fecha))->last();
            $dia = $cobro?->fecha ?? $ajuste->fecha;

            if ($dia->betweenIncluded($inicio, $fin)) {
                $filas->push($fila($ajuste, $dia));
            }
        }

        return $filas->values();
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
            ->get(['id', 'codigo', 'estado', 'destinatario_nombre', 'ubicacion', 'costo_almacenaje', 'created_at', 'llego_at', 'almacenaje_desde', 'fecha_entrega']);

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

        // Lo cobrado, con las correcciones en el día del cobro, como en los ingresos
        $cobros = self::movimientosDelPeriodo($desde, $hasta)
            ->groupBy('user_id')
            ->map(fn (Collection $filas) => (object) ['total' => $filas->sum('monto')]);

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

        // Cada caja contra su propio último cierre (V4, parte 4c: una caja por sucursal). Con el máximo de todas, el
        // general mirando «Todas» daba por cerrado lo de una sucursal que la otra ya había pasado
        $ultimos = CierreCaja::query()->selectRaw('sucursal_id, MAX(hasta_id) as hasta')->groupBy('sucursal_id')->pluck('hasta', 'sucursal_id');
        $sinCerrar = Movimiento::query()->where(function ($q) use ($ultimos): void {
            $q->whereNotIn('sucursal_id', $ultimos->keys()->all())->orWhereNull('sucursal_id');

            foreach ($ultimos as $sucursal => $hasta) {
                $q->orWhere(fn ($una) => $una->where('sucursal_id', $sucursal)->where('id', '>', (int) $hasta));
            }
        });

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