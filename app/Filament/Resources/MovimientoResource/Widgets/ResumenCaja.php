<?php

namespace App\Filament\Resources\MovimientoResource\Widgets;

use App\Models\Movimiento;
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
        // Lo cobrado, sin las salidas (los gastos y retiros, V4 parte 4c), que van en su propia tarjeta
        $cobros = (clone $consulta)->whereNotIn('tipo', Movimiento::SALIDAS);

        $total = (float) (clone $cobros)->sum('monto');
        $efectivo = (float) (clone $cobros)->where('metodo', 'efectivo')->sum('monto');
        $qr = (float) (clone $cobros)->where('metodo', 'qr')->sum('monto');
        $salidas = -(float) (clone $consulta)->whereIn('tipo', Movimiento::SALIDAS)->sum('monto');
        $cantidad = (clone $consulta)->count();
        $modificados = (clone $consulta)->where('modificado', true)->count();

        return [
            ...($salidas > 0 ? [Stat::make('Salidas', 'Bs ' . number_format($salidas, 2))
                ->description('Gastos y retiros')
                ->color('danger')] : []),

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