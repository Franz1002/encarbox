<?php

namespace App\Filament\Widgets\Resumen;

use App\Services\ResumenNegocio;
use Filament\Widgets\Widget;

class CustodiaWidget extends Widget
{
    protected static string $view = 'filament.widgets.resumen.custodia';

    protected static ?int $sort = 6;

    public static function canView(): bool
    {
        return auth()->user()?->hasRole('admin') ?? false;
    }

    protected function getViewData(): array
    {
        return ['c' => ResumenNegocio::custodia()];
    }
}