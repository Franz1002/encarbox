<?php

namespace App\Filament\Widgets;

use App\Models\Package;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class PackagesChartWidget extends ChartWidget
{
    protected static ?string $heading = 'Paquetes registrados (últimos 30 días)';

    // Evita que el gráfico se refresque solo cada 5 segundos
    protected static ?string $pollingInterval = null;

    protected function getData(): array
    {
        // Una sola consulta agrupada por día (antes eran 30 consultas)
        // Uno por sucursal (V4): si no, una oficina vería por un minuto los números de la otra
        $porDia = Cache::remember('dashboard.chart30.' . (\App\Services\Sucursales::filtro() ?? 'todas'), 60, fn () => Package::query()
            ->where('created_at', '>=', today()->subDays(29))
            ->selectRaw('DATE(created_at) as dia, COUNT(*) as total')
            ->groupBy('dia')
            ->pluck('total', 'dia')
            ->all());

        $dias = collect(range(29, 0))->map(fn ($n) => today()->subDays($n));

        return [
            'datasets' => [
                [
                    'label' => 'Paquetes',
                    'data' => $dias->map(fn ($d) => (int) ($porDia[$d->toDateString()] ?? 0))->all(),
                    'borderColor' => '#e8a33d',
                    'backgroundColor' => 'rgba(232, 163, 61, 0.1)',
                    'pointBackgroundColor' => '#e8a33d',
                    'pointBorderColor' => '#e8a33d',
                    'pointRadius' => 2,
                    'pointHoverRadius' => 5,
                    'fill' => true,
                    'tension' => 0.3,
                    'borderWidth' => 2,
                ],
            ],
            'labels' => $dias->map(fn ($d) => $d->format('d/m'))->all(),
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => [
                'legend' => ['display' => false],
            ],
            'scales' => [
                'x' => [
                    'grid' => ['color' => 'rgba(148, 163, 184, 0.08)'],
                ],
                'y' => [
                    'grid' => ['color' => 'rgba(148, 163, 184, 0.08)'],
                    'beginAtZero' => true,
                ],
            ],
        ];
    }

    public static function canView(): bool
    {
        return Auth::user()->hasRole('admin');
    }
}