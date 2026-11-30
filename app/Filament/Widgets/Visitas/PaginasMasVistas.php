<?php

namespace App\Filament\Widgets\Visitas;

use App\Services\VisitasSitio;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;

/** Las páginas del sitio más vistas, con cuántas personas vieron cada una. */
class PaginasMasVistas extends Widget
{
    use InteractsWithPageFilters;

    protected static string $view = 'filament.widgets.visitas.paginas-mas-vistas';

    protected static ?int $sort = 4;

    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_REPORTES);
    }

    protected function getViewData(): array
    {
        $p = Periodo::resolver($this->filters);

        return ['filas' => VisitasSitio::porPagina($p['desde'], $p['hasta'])];
    }
}
