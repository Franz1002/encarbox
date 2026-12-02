<?php

namespace App\Filament\Widgets\Resumen;

use App\Services\ResumenNegocio;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class IngresosStats extends BaseWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 2;
    protected static ?string $pollingInterval = null;

    /** Administradores y caja ven el mismo resumen (App\Support\Permisos). */
    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_RESUMEN);
    }

    public function getHeading(): ?string
    {
        return 'Ingresos · ' . Periodo::resolver($this->filters)['etiqueta'];
    }

    protected function getStats(): array
    {
        $p = Periodo::resolver($this->filters);

        $actual = ResumenNegocio::ingresos($p['desde'], $p['hasta']);
        $anterior = ResumenNegocio::ingresos($p['desde_ant'], $p['hasta_ant']);
        $variacion = ResumenNegocio::variacion($actual['total'], $anterior['total']);

        $parte = fn (float $valor) => $actual['total'] > 0
            ? round($valor / $actual['total'] * 100) . '% del total'
            : '—';

        return [
            Stat::make('Ingresos del período', 'Bs ' . number_format($actual['total'], 2))
                ->description($variacion['texto'])
                ->descriptionIcon($variacion['icono'])
                ->color($variacion['color']),

            Stat::make('Efectivo', 'Bs ' . number_format($actual['efectivo'], 2))
                ->description($parte($actual['efectivo'])),

            Stat::make('QR', 'Bs ' . number_format($actual['qr'], 2))
                ->description($parte($actual['qr'])),

            Stat::make('Cobros extra', 'Bs ' . number_format($actual['recargo'] + $actual['domicilio'], 2))
                ->description('Recargos Bs ' . number_format($actual['recargo'], 2) . ' · Domicilio Bs ' . number_format($actual['domicilio'], 2)),
        ];
    }
}