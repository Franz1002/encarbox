<?php

namespace App\Services;

use App\Models\Movimiento;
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

        $porTipo = collect(Movimiento::TIPOS)
            ->map(function ($etiqueta, $tipo) use ($movimientos, $suma) {
                $grupo = $movimientos->where('tipo', $tipo);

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
                    'ajuste' => $suma($grupo->where('tipo', 'ajuste')),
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

        // Lo que conviene revisar: montos modificados y ajustes manuales
        $revisar = $movimientos
            ->filter(fn ($m) => $m->modificado || $m->tipo === 'ajuste')
            ->values();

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
            'totales' => [
                'cantidad' => $movimientos->count(),
                'total' => $suma($movimientos),
                'efectivo' => $suma($movimientos, 'efectivo'),
                'qr' => $suma($movimientos, 'qr'),
                'modificados' => $movimientos->where('modificado', true)->count(),
                'ajustes' => $suma($movimientos->where('tipo', 'ajuste')),
            ],
        ];
    }
}