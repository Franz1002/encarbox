<?php

namespace App\Filament\Widgets\Resumen;

use App\Services\ResumenNegocio;
use App\Support\Permisos;
use Filament\Widgets\Widget;

class CustodiaWidget extends Widget
{
    protected static string $view = 'filament.widgets.resumen.custodia';

    protected static ?int $sort = 6;

    /** Administradores y caja ven el mismo resumen (App\Support\Permisos). */
    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_RESUMEN);
    }

    protected function getViewData(): array
    {
        return ['c' => ResumenNegocio::custodia()];
    }
}