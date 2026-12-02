<?php

namespace App\Filament\Widgets\Resumen;

use App\Services\ResumenNegocio;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;

class TopRemitentesWidget extends Widget
{
    use InteractsWithPageFilters;

    protected static string $view = 'filament.widgets.resumen.top-remitentes';

    protected static ?int $sort = 9;

    /** Administradores y caja ven el mismo resumen (App\Support\Permisos). */
    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_RESUMEN);
    }

    protected function getViewData(): array
    {
        $p = Periodo::resolver($this->filters);

        return [
            'filas' => ResumenNegocio::topRemitentes($p['desde'], $p['hasta']),
            'etiqueta' => $p['etiqueta'],
        ];
    }
}