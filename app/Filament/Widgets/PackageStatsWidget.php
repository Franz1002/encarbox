<?php

namespace App\Filament\Widgets;

use App\Models\Package;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

class PackageStatsWidget extends BaseWidget
{
    protected function getStats(): array
    {
        $hoy = Package::whereDate('created_at', today());
        $mes = Package::whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year);

        return [
            Stat::make('Paquetes hoy', $hoy->count())
                ->description('Bs. ' . number_format($hoy->sum('costo_almacenaje'), 2) . ' en almacenaje')
                ->color('success'),

            Stat::make('Paquetes este mes', $mes->count())
                ->description('Bs. ' . number_format($mes->sum('costo_almacenaje'), 2) . ' en almacenaje')
                ->color('info'),

            Stat::make('Pendientes de recoger', Package::where('estado', 'pendiente')->count())
                ->description('Paquetes esperando destinatario')
                ->color('warning'),
        ];
    }

    public static function canView(): bool
    {
        return Auth::user()->hasRole('admin');
    }
}