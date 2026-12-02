<?php

namespace App\Filament\Widgets\Resumen;

use App\Services\ResumenNegocio;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class PaquetesPorDiaChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 5;
    protected static ?string $pollingInterval = null;
    protected static ?string $maxHeight = '280px';

    /** Administradores y caja ven el mismo resumen (App\Support\Permisos). */
    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_RESUMEN);
    }

    public function getHeading(): ?string
    {
        return 'Paquetes recibidos y entregados por día';
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $p = Periodo::resolver($this->filters);

        $recibidos = ResumenNegocio::recibidosPorDia($p['desde'], $p['hasta']);
        $entregados = ResumenNegocio::entregadosPorDia($p['desde'], $p['hasta']);

        $dias = collect(range(0, $p['dias'] - 1))->map(fn ($i) => $p['desde']->copy()->addDays($i));

        return [
            'datasets' => [
                [
                    'label' => 'Recibidos',
                    'data' => $dias->map(fn ($d) => (int) $recibidos->get($d->toDateString(), 0))->all(),
                    'borderColor' => '#e8a33d',
                    'backgroundColor' => 'rgba(232, 163, 61, 0.1)',
                    'tension' => 0.3,
                ],
                [
                    'label' => 'Entregados',
                    'data' => $dias->map(fn ($d) => (int) $entregados->get($d->toDateString(), 0))->all(),
                    'borderColor' => '#7fae87',
                    'backgroundColor' => 'rgba(127, 174, 135, 0.1)',
                    'tension' => 0.3,
                ],
            ],
            'labels' => $dias->map(fn ($dia) => $dia->format('d/m'))->all(),
        ];
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => true, 'position' => 'bottom']],
            'scales' => ['y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]],
        ];
    }
}