<?php

namespace App\Filament\Widgets\Domicilios;

use App\Services\ReporteDomicilios;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** El reporte de domicilios, día por día: los entregados y los "no estaba". */
class EntregasPorDiaChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 2;

    protected static ?string $pollingInterval = null;

    protected static ?string $maxHeight = '280px';

    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_REPORTES);
    }

    public function getHeading(): ?string
    {
        return 'Por día';
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $p = Periodo::resolver($this->filters);
        $entregas = ReporteDomicilios::entregasPorDia($p['desde'], $p['hasta']);
        $noEstaba = ReporteDomicilios::noEstabaPorDia($p['desde'], $p['hasta']);
        $dias = collect(range(0, $p['dias'] - 1))->map(fn (int $i) => $p['desde']->copy()->addDays($i));

        // Los colores de "success" y "danger" del panel (AdminPanelProvider): el gráfico no lee las variables CSS
        return [
            'datasets' => [
                [
                    'label' => 'Entregados',
                    'data' => $dias->map(fn ($d) => $entregas->get($d->toDateString(), 0))->all(),
                    'backgroundColor' => '#7fae87',
                    'borderRadius' => 4,
                ],
                [
                    'label' => 'No estaba',
                    'data' => $dias->map(fn ($d) => $noEstaba->get($d->toDateString(), 0))->all(),
                    'backgroundColor' => '#c9736f',
                    'borderRadius' => 4,
                ],
            ],
            'labels' => $dias->map(fn ($d) => $d->format('d/m'))->all(),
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
