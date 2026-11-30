<?php

namespace App\Filament\Widgets\Visitas;

use App\Services\VisitasSitio;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;

/** De dónde llega la gente al sitio: TikTok, Google, WhatsApp, directo…; con cuántas por un anuncio y qué otros sitios. */
class DeDondeVienen extends Widget
{
    use InteractsWithPageFilters;

    protected static string $view = 'filament.widgets.visitas.de-donde-vienen';

    protected static ?int $sort = 3;

    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_REPORTES);
    }

    protected function getViewData(): array
    {
        $p = Periodo::resolver($this->filters);

        return VisitasSitio::porOrigen($p['desde'], $p['hasta']);
    }
}
