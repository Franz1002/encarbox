<?php

namespace App\Support;

use Illuminate\Support\Carbon;

class Periodo
{
    public const OPCIONES = [
        'hoy' => 'Hoy',
        'ayer' => 'Ayer',
        'semana' => 'Esta semana',
        'mes' => 'Este mes',
        'mes_anterior' => 'Mes anterior',
        'ultimos_30' => 'Últimos 30 días',
        'rango' => 'Fechas exactas',
    ];

    /**
     * Convierte lo que eligió el usuario en fechas, junto con el período anterior de igual duración.
     *
     * @return array{desde: Carbon, hasta: Carbon, desde_ant: Carbon, hasta_ant: Carbon, dias: int, etiqueta: string}
     */
    public static function resolver(?array $filtros): array
    {
        $clave = $filtros['periodo'] ?? 'mes';
        $hoy = today();

        switch ($clave) {
            case 'hoy':
                $desde = $hoy->copy();
                $hasta = $hoy->copy();
                break;

            case 'ayer':
                $desde = $hoy->copy()->subDay();
                $hasta = $hoy->copy()->subDay();
                break;

            case 'semana':
                $desde = now()->startOfWeek()->startOfDay();
                $hasta = $hoy->copy();
                break;

            case 'mes_anterior':
                $desde = now()->subMonthNoOverflow()->startOfMonth()->startOfDay();
                $hasta = $desde->copy()->endOfMonth()->startOfDay();
                break;

            case 'ultimos_30':
                $desde = $hoy->copy()->subDays(29);
                $hasta = $hoy->copy();
                break;

            case 'rango':
                $desde = filled($filtros['desde'] ?? null)
                    ? Carbon::parse($filtros['desde'])->startOfDay()
                    : $hoy->copy()->startOfMonth();
                $hasta = filled($filtros['hasta'] ?? null)
                    ? Carbon::parse($filtros['hasta'])->startOfDay()
                    : $hoy->copy();

                if ($desde->gt($hasta)) {
                    [$desde, $hasta] = [$hasta, $desde];
                }
                break;

            default: // mes
                $desde = now()->startOfMonth()->startOfDay();
                $hasta = $hoy->copy();
        }

        $dias = (int) $desde->diffInDays($hasta) + 1;
        $hastaAnterior = $desde->copy()->subDay();
        $desdeAnterior = $hastaAnterior->copy()->subDays($dias - 1);

        return [
            'desde' => $desde,
            'hasta' => $hasta,
            'desde_ant' => $desdeAnterior,
            'hasta_ant' => $hastaAnterior,
            'dias' => $dias,
            'etiqueta' => $desde->format('d/m/Y') . ($dias > 1 ? ' al ' . $hasta->format('d/m/Y') : ''),
        ];
    }
}