<?php

namespace App\Filament\Widgets\Domicilios;

use App\Services\ReporteDomicilios;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;

/** El reporte de domicilios por distancia, con los tramos de Zonas y precios. */
class PorDistancia extends Widget
{
    use InteractsWithPageFilters;

    protected static string $view = 'filament.widgets.domicilios.por-distancia';

    protected static ?int $sort = 3;

    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_REPORTES);
    }

    protected function getViewData(): array
    {
        $p = Periodo::resolver($this->filters);
        $filas = ReporteDomicilios::porDistancia($p['desde'], $p['hasta']);
        $total = array_sum(array_column($filas, 'entregas'));

        return [
            // La barra de cada fila: su parte del total
            'filas' => array_map(fn (array $f): array => $f + ['parte' => $total > 0 ? round(100 * $f['entregas'] / $total) : 0], $filas),
            'total' => $total,
        ];
    }
}
