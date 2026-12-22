<?php

namespace App\Services;

use App\Models\CierreCaja;
use App\Models\Movimiento;
use App\Models\Package;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class InformeCaja
{
    /**
     * Calcula todo lo que necesitan el Excel y el PDF a partir del libro de caja.
     */
    public static function generar(string $desde, string $hasta): array
    {
        $movimientos = Movimiento::entreFechas($desde, $hasta)
            ->orderBy('fecha')
            ->orderBy('id')
            ->get();

        $suma = function (Collection $coleccion, ?string $metodo = null): float {
            if ($metodo !== null) {
                $coleccion = $coleccion->where('metodo', $metodo);
            }

            return round((float) $coleccion->sum(fn ($m) => (float) $m->monto), 2);
        };

        // Los cobros por tipo; las salidas (gastos y retiros, V4 parte 4c) van aparte, por categoría
        $porTipo = collect(Movimiento::TIPOS)
            ->except(Movimiento::SALIDAS)
            ->map(function ($etiqueta, $tipo) use ($movimientos, $suma) {
                $grupo = $movimientos->where('tipo', $tipo)->whereNull('salida');

                return [
                    'tipo' => $etiqueta,
                    'cantidad' => $grupo->count(),
                    'efectivo' => $suma($grupo, 'efectivo'),
                    'qr' => $suma($grupo, 'qr'),
                    'total' => $suma($grupo),
                ];
            })
            ->values();

        $porDia = $movimientos
            ->groupBy(fn ($m) => $m->fecha->toDateString())
            ->map(function ($grupo, $dia) use ($suma) {
                return [
                    'fecha' => Carbon::parse($dia),
                    'registro' => $suma($grupo->where('tipo', 'registro')),
                    'recargo' => $suma($grupo->where('tipo', 'recargo')),
                    'domicilio' => $suma($grupo->where('tipo', 'domicilio')),
                    'ajuste' => $suma($grupo->where('tipo', 'ajuste')->whereNull('salida')),
                    'salidas' => $suma($grupo->filter->esSalida()),
                    'efectivo' => $suma($grupo, 'efectivo'),
                    'qr' => $suma($grupo, 'qr'),
                    'total' => $suma($grupo),
                    'cantidad' => $grupo->count(),
                ];
            })
            ->values();

        $porUsuario = $movimientos
            ->groupBy(fn ($m) => $m->user_nombre ?: 'Sin usuario')
            ->map(fn ($grupo, $nombre) => [
                'usuario' => $nombre,
                'cantidad' => $grupo->count(),
                'efectivo' => $suma($grupo, 'efectivo'),
                'qr' => $suma($grupo, 'qr'),
                'total' => $suma($grupo),
            ])
            ->sortBy('usuario')
            ->values();

        // Con sus correcciones (App\Services\SalidasCaja::corregir): suman lo que de verdad salió
        $salidas = $movimientos->filter->esSalida();

        // Las salidas por categoría (lo pidió el contador): los retiros en su propia fila. En positivo: lo que salió
        $salidasPorCategoria = $salidas
            ->groupBy(fn ($m) => $m->tipoDeSalida() === 'retiro' ? 'Retiro' : 'Gasto' . (isset(Movimiento::CATEGORIAS[$m->categoria]) ? ' · ' . Movimiento::CATEGORIAS[$m->categoria] : ''))
            ->map(fn ($grupo, $categoria) => [
                'categoria' => $categoria,
                'cantidad' => $grupo->where('tipo', '!=', 'ajuste')->count(),
                'efectivo' => -$suma($grupo, 'efectivo'),
                'cuenta' => -$suma($grupo, 'qr'),
                'total' => -$suma($grupo),
            ])
            ->sortBy('categoria')
            ->values();

        // Lo que conviene revisar: montos modificados y ajustes manuales
        $revisar = $movimientos
            ->filter(fn ($m) => $m->modificado || $m->tipo === 'ajuste')
            ->values();

        $entregados = self::entregados($desde, $hasta);

        return [
            'desde' => Carbon::parse($desde),
            'hasta' => Carbon::parse($hasta),
            'generado' => now(),
            'generado_por' => auth()->user()?->name ?? '-',
            'movimientos' => $movimientos,
            'por_tipo' => $porTipo,
            'por_dia' => $porDia,
            'por_usuario' => $porUsuario,
            'revisar' => $revisar,
            'salidas' => $salidas->values(),
            'salidas_por_categoria' => $salidasPorCategoria,
            'cierres' => self::cierres($desde, $hasta),
            'paquetes_por_tarifa' => self::paquetesPorTarifa($entregados),
            'paquetes_por_cobrado' => self::paquetesPorCobrado($entregados),
            'domicilios_por_precio' => self::domiciliosPorPrecio($desde, $hasta),
            'totales' => [
                'cantidad' => $movimientos->count(),
                'total' => $suma($movimientos),
                'efectivo' => $suma($movimientos, 'efectivo'),
                'qr' => $suma($movimientos, 'qr'),
                'modificados' => $movimientos->where('modificado', true)->count(),
                'ajustes' => $suma($movimientos->where('tipo', 'ajuste')->whereNull('salida')),
                'salidas_cantidad' => $salidas->where('tipo', '!=', 'ajuste')->count(),
                'salidas_efectivo' => $suma($salidas, 'efectivo'),
                'salidas_qr' => $suma($salidas, 'qr'),
                'salidas' => $suma($salidas),
            ],
        ];
    }

    /** Los cierres de caja del período (de la caja que se mira, con el filtro del panel). */
    private static function cierres(string $desde, string $hasta): Collection
    {
        return CierreCaja::query()
            ->with('sucursal:id,nombre')
            ->where('created_at', '>=', Carbon::parse($desde)->startOfDay())
            ->where('created_at', '<=', Carbon::parse($hasta)->endOfDay())
            ->orderBy('id')
            ->get();
    }

    /**
     * Los paquetes entregados en el período, con su tarifa y lo que se cobró de almacenaje por cada uno, también lo que
     * pagó el remitente al dejarlo (y sin lo que se le quitó por estar mal marcado: PagoRemitente::quitar). Los paquetes
     * son los de la oficina que se mira; lo cobrado, de cualquier caja: el pago de uno que viajó pudo entrar en la otra
     * (App\Services\Traslados).
     *
     * @return Collection<int, array{tarifa: float, cobrado: float}>
     */
    private static function entregados(string $desde, string $hasta): Collection
    {
        $entregados = Package::query()
            ->where('estado', 'entregado')
            ->where('fecha_entrega', '>=', Carbon::parse($desde)->startOfDay())
            ->where('fecha_entrega', '<=', Carbon::parse($hasta)->endOfDay())
            ->get(['id', 'costo_almacenaje']);

        // De a 500: el Excel puede ser de un año entero, y la base no acepta una lista sin fin
        $cobrado = $entregados->pluck('id')->chunk(500)->reduce(fn (array $ya, Collection $ids): array => $ya + Movimiento::withoutGlobalScope(Movimiento::FILTRO_SUCURSAL)
            ->whereIn('package_id', $ids)
            ->where(fn ($q) => $q->whereIn('tipo', ['registro', 'recargo'])
                ->orWhere(fn ($q) => $q->where('tipo', 'ajuste')->where('concepto', PagoRemitente::CONCEPTO_QUITADO)))
            ->selectRaw('package_id, SUM(monto) as total')
            ->groupBy('package_id')
            ->pluck('total', 'package_id')
            ->all(), []);

        return $entregados->toBase()->map(fn (Package $p): array => [
            'tarifa' => round((float) $p->costo_almacenaje, 2),
            'cobrado' => round((float) ($cobrado[$p->id] ?? 0), 2),
        ]);
    }

    /**
     * Por su tarifa de almacenaje (lo pidió el contador el 21 de diciembre: «cuántos paquetes se recogieron de Bs 2, Bs 3,
     * Bs 4, Bs 5»), con lo que se cobró por ellos: uno de Bs 3 que estuvo dos semanas pagó Bs 6.
     *
     * @return Collection<int, array{tarifa: float, paquetes: int, cobrado: float}>
     */
    private static function paquetesPorTarifa(Collection $entregados): Collection
    {
        return self::agrupados($entregados, 'tarifa');
    }

    /**
     * Los mismos, por lo que se cobró por cada uno (22 de diciembre, Franz pidió las dos): ese de Bs 3 que estuvo dos
     * semanas va con los de Bs 6. En Bs 0, los que no pagaron nada. Suman lo mismo que por tarifa.
     *
     * @return Collection<int, array{monto: float, paquetes: int, cobrado: float}>
     */
    private static function paquetesPorCobrado(Collection $entregados): Collection
    {
        return self::agrupados($entregados, 'cobrado', 'monto');
    }

    private static function agrupados(Collection $entregados, string $por, ?string $nombre = null): Collection
    {
        return $entregados
            ->groupBy(fn (array $p): string => number_format($p[$por], 2, '.', ''))
            ->map(fn (Collection $grupo, string $monto): array => [
                $nombre ?? $por => (float) $monto,
                'paquetes' => $grupo->count(),
                'cobrado' => round((float) $grupo->sum('cobrado'), 2),
            ])
            ->sortBy($nombre ?? $por)
            ->values();
    }

    /**
     * Los domicilios entregados en el período, por su precio (el mismo pedido del contador: «cuánto de domicilio»).
     *
     * @return Collection<int, array{precio: float, domicilios: int, total: float}>
     */
    private static function domiciliosPorPrecio(string $desde, string $hasta): Collection
    {
        return Package::query()
            ->where('estado', 'entregado')
            ->where('domicilio', true)
            ->whereNotNull('domicilio_monto')
            ->where('fecha_entrega', '>=', Carbon::parse($desde)->startOfDay())
            ->where('fecha_entrega', '<=', Carbon::parse($hasta)->endOfDay())
            ->get(['id', 'domicilio_monto'])
            ->groupBy(fn ($p) => number_format((float) $p->domicilio_monto, 2, '.', ''))
            ->map(fn ($grupo, $precio) => [
                'precio' => (float) $precio,
                'domicilios' => $grupo->count(),
                'total' => round((float) $precio * $grupo->count(), 2),
            ])
            ->sortBy('precio')
            ->values();
    }
}
