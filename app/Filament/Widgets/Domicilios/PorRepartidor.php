<?php

namespace App\Filament\Widgets\Domicilios;

use App\Services\ReporteDomicilios;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;

/** El reporte de domicilios por repartidor: entregas, "no estaba", recojos y lo cobrado de sus entregas. */
class PorRepartidor extends Widget
{
    use InteractsWithPageFilters;

    protected static string $view = 'filament.widgets.domicilios.por-repartidor';

    protected static ?int $sort = 4;

    protected int | string | array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_REPORTES);
    }

    protected function getViewData(): array
    {
        $p = Periodo::resolver($this->filters);
        $filas = ReporteDomicilios::porRepartidor($p['desde'], $p['hasta']);

        return [
            'filas' => $filas,
            'total' => [
                'entregas' => $filas->sum('entregas'),
                'no_estaba' => $filas->sum('no_estaba'),
                'recojos' => $filas->sum('recojos'),
                'cobrado' => round((float) $filas->sum('cobrado'), 2),
            ],
        ];
    }
}
