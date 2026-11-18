<?php

namespace App\Filament\Widgets\Domicilios;

use App\Services\ReporteDomicilios;
use App\Services\TarifaDomicilio;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;

/**
 * El mapa del reporte de domicilios: un punto por domicilio entregado en el período, donde lo pidió el cliente, con
 * los anillos de los tramos de precio de referencia (public/js/mapa-entregas.js, sobre mapa-encarbox.js). Solo
 * para mirar. Se carga junto con la página (no después, como los demás widgets): así sus guiones ya están cuando
 * Alpine arma el mapa.
 */
class MapaEntregas extends Widget
{
    use InteractsWithPageFilters;

    protected static string $view = 'filament.widgets.domicilios.mapa-entregas';

    protected static ?int $sort = 5;

    protected static bool $isLazy = false;

    protected int | string | array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_REPORTES);
    }

    protected function getViewData(): array
    {
        $p = Periodo::resolver($this->filters);
        $puntos = ReporteDomicilios::puntos($p['desde'], $p['hasta']);
        $entregados = ReporteDomicilios::entregados($p['desde'], $p['hasta'])->count();

        return [
            'config' => [
                'datos' => asset('mapa/cochabamba.json'),
                'oficina' => config('encarbox.oficina'),
                'zonas' => TarifaDomicilio::paraMapa(),
                'puntos' => $puntos,
            ],
            // Al cambiar el período cambia la clave: Livewire reemplaza el bloque y el mapa se arma de nuevo
            'clave' => md5($p['desde']->toDateString() . $p['hasta']->toDateString() . count($puntos)),
            'enMapa' => count($puntos),
            'sinUbicacion' => max(0, $entregados - count($puntos)),
        ];
    }
}
