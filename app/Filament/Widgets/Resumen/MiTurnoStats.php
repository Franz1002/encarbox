<?php

namespace App\Filament\Widgets\Resumen;

use App\Models\Movimiento;
use App\Models\Package;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class MiTurnoStats extends BaseWidget
{
    protected static ?int $sort = 1;
    protected static ?string $pollingInterval = null;

    public function getHeading(): ?string
    {
        return 'Tu turno de hoy';
    }

    protected function getStats(): array
    {
        $id = auth()->id();
        $hoy = today()->toDateString();

        $registrados = Package::query()
            ->where('registrado_por', $id)
            ->entreFechas($hoy, $hoy)
            ->count();

        $entregados = Package::query()
            ->where('entregado_por', $id)
            ->where('estado', 'entregado')
            ->whereBetween('fecha_entrega', [today()->startOfDay(), today()->endOfDay()])
            ->count();

        $cobrado = (float) Movimiento::query()
            ->where('user_id', $id)
            ->entreFechas($hoy, $hoy)
            ->sum('monto');

        return [
            Stat::make('Registraste', $registrados)->description('paquete(s) hoy'),
            Stat::make('Entregaste', $entregados)->description('paquete(s) hoy'),
            Stat::make('Cobraste', 'Bs ' . number_format($cobrado, 2))->description('en el libro de caja, hoy'),
        ];
    }
}