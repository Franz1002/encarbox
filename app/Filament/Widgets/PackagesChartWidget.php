<?php

namespace App\Filament\Widgets;

use App\Models\Package;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Auth;

class PackagesChartWidget extends ChartWidget
{
    protected static ?string $heading = 'Paquetes registrados (últimos 30 días)';

    protected function getData(): array
    {
        $datos = collect(range(29, 0))->map(function ($diasAtras) {
            $fecha = now()->subDays($diasAtras);
            return [
                'fecha' => $fecha->format('d/m'),
                'total' => Package::whereDate('created_at', $fecha)->count(),
            ];
        });

        return [
            'datasets' => [
                [
                    'label' => 'Paquetes',
                    'data' => $datos->pluck('total'),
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
            'labels' => $datos->pluck('fecha'),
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