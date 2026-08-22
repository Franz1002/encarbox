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
                    'borderColor' => '#1a9e88',
                    'backgroundColor' => 'rgba(26, 158, 136, 0.1)',
                ],
            ],
            'labels' => $datos->pluck('fecha'),
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }

    public static function canView(): bool
    {
        return Auth::user()->hasRole('admin');
    }
}