<?php

namespace App\Filament\Widgets\Resumen;

use App\Models\Package;
use App\Services\ResumenNegocio;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class OperacionStats extends BaseWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 3;
    protected static ?string $pollingInterval = null;

    /** Administradores y caja ven el mismo resumen (App\Support\Permisos). */
    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_RESUMEN);
    }

    public function getHeading(): ?string
    {
        return 'Operación · ' . Periodo::resolver($this->filters)['etiqueta'];
    }

    protected function getStats(): array
    {
        $p = Periodo::resolver($this->filters);

        $actual = ResumenNegocio::operacion($p['desde'], $p['hasta']);
        $anterior = ResumenNegocio::operacion($p['desde_ant'], $p['hasta_ant']);
        $variacion = ResumenNegocio::variacion($actual['recibidos'], $anterior['recibidos']);
        $custodia = ResumenNegocio::custodia();

        return [
            Stat::make('Paquetes recibidos', $actual['recibidos'])
                ->description($variacion['texto'])
                ->descriptionIcon($variacion['icono'])
                ->color($variacion['color']),

            Stat::make('Paquetes entregados', $actual['entregados'])
                ->description($actual['domicilios'] . ' a domicilio'),

            Stat::make('En custodia ahora', $custodia['total'])
                ->description($custodia['viejos'] > 0
                    ? $custodia['viejos'] . ' con más de ' . $custodia['dias_viejos'] . ' días'
                    : 'Ninguno con mucha antigüedad')
                ->color($custodia['viejos'] > 0 ? 'warning' : 'gray'),

            Stat::make(
                'Permanencia promedio',
                $actual['permanencia'] !== null ? number_format((float) $actual['permanencia'], 1) . ' días' : '—'
            )->description('de los paquetes entregados'),
        ];
    }
}