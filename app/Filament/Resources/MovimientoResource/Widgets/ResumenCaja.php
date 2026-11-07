<?php

namespace App\Filament\Resources\MovimientoResource\Widgets;

use App\Filament\Resources\MovimientoResource\Pages\ListMovimientos;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ResumenCaja extends BaseWidget
{
    use InteractsWithPageTable;

    protected static ?string $pollingInterval = null;

    protected function getTablePage(): string
    {
        return ListMovimientos::class;
    }

    protected function getStats(): array
    {
        $consulta = $this->getPageTableQuery()->reorder();

        $total = (float) (clone $consulta)->sum('monto');
        $efectivo = (float) (clone $consulta)->where('metodo', 'efectivo')->sum('monto');
        $qr = (float) (clone $consulta)->where('metodo', 'qr')->sum('monto');
        $cantidad = (clone $consulta)->count();
        $modificados = (clone $consulta)->where('modificado', true)->count();

        return [
            Stat::make('Total cobrado', 'Bs ' . number_format($total, 2))
                ->description($cantidad . ' movimiento(s)')
                ->color('success'),

            Stat::make('Efectivo', 'Bs ' . number_format($efectivo, 2))
                ->description('Lo que debe haber en caja')
                ->color('gray'),

            Stat::make('QR', 'Bs ' . number_format($qr, 2))
                ->description('Cobrado por QR')
                ->color('gray'),

            Stat::make('Montos modificados', (string) $modificados)
                ->description($modificados > 0 ? 'Revísalos en la tabla' : 'Ninguno')
                ->color($modificados > 0 ? 'warning' : 'gray'),
        ];
    }
}