<?php

namespace App\Filament\Widgets\Resumen;

use App\Services\ResumenNegocio;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class IngresosPorDiaChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 4;
    protected static ?string $pollingInterval = null;
    protected static ?string $maxHeight = '280px';

    /** Administradores y caja ven el mismo resumen (App\Support\Permisos). */
    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_RESUMEN);
    }

    public function getHeading(): ?string
    {
        return 'Ingresos por día (Bs)';
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $p = Periodo::resolver($this->filters);
        $porDia = ResumenNegocio::ingresosPorDia($p['desde'], $p['hasta']);

        $dias = collect(range(0, $p['dias'] - 1))->map(fn ($i) => $p['desde']->copy()->addDays($i));

        $serie = fn (string $tipo) => $dias->map(function ($dia) use ($porDia, $tipo) {
            $filas = $porDia->get($dia->toDateString());

            return $filas ? round((float) $filas->where('tipo', $tipo)->sum('total'), 2) : 0;
        })->all();

        $datasets = [
            ['label' => 'Almacenaje', 'data' => $serie('registro'), 'backgroundColor' => '#7fae87'],
            ['label' => 'Recargo', 'data' => $serie('recargo'), 'backgroundColor' => '#e8a33d'],
            ['label' => 'Domicilio', 'data' => $serie('domicilio'), 'backgroundColor' => '#64748b'],
        ];

        $ajustes = $serie('ajuste');

        if (array_sum($ajustes) != 0) {
            $datasets[] = ['label' => 'Ajuste', 'data' => $ajustes, 'backgroundColor' => '#c9736f'];
        }

        return [
            'datasets' => $datasets,
            'labels' => $dias->map(fn ($dia) => $dia->format('d/m'))->all(),
        ];
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => true, 'position' => 'bottom']],
            'scales' => [
                'x' => ['stacked' => true],
                'y' => ['stacked' => true, 'beginAtZero' => true],
            ],
        ];
    }
}