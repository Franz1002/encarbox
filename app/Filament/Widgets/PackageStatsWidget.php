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
        $mesActual = Package::whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year);
        $mesAnterior = Package::whereMonth('created_at', now()->subMonth()->month)
            ->whereYear('created_at', now()->subMonth()->year);

        $totalMesActual = $mesActual->count();
        $totalMesAnterior = $mesAnterior->count();

        $diferencia = $totalMesAnterior > 0
            ? round((($totalMesActual - $totalMesAnterior) / $totalMesAnterior) * 100)
            : ($totalMesActual > 0 ? 100 : 0);

        $descripcionComparacion = $diferencia >= 0
            ? "+{$diferencia}% vs. mes anterior"
            : "{$diferencia}% vs. mes anterior";

        $tendencia7dias = collect(range(6, 0))->map(
            fn ($diasAtras) => Package::whereDate('created_at', now()->subDays($diasAtras))->count()
        )->toArray();

        return [
            Stat::make('Paquetes hoy', $hoy->count())
                ->description('Bs. ' . number_format($hoy->sum('costo_almacenaje'), 2) . ' en almacenaje')
                ->descriptionIcon('heroicon-m-banknotes')
                ->icon('heroicon-o-cube')
                ->chart($tendencia7dias)
                ->color('success'),

            Stat::make('Paquetes este mes', $totalMesActual)
                ->description($descripcionComparacion)
                ->descriptionIcon($diferencia >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
                ->icon('heroicon-o-archive-box')
                ->color($diferencia >= 0 ? 'success' : 'danger'),

            Stat::make('Pendientes de recoger', Package::where('estado', 'pendiente')->count())
                ->description('Paquetes esperando destinatario')
                ->descriptionIcon('heroicon-m-clock')
                ->icon('heroicon-o-truck')
                ->color('warning'),
        ];
    }

    public static function canView(): bool
    {
        return Auth::user()->hasRole('admin');
    }
}
