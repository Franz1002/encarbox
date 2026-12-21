<?php

namespace App\Filament\Widgets;

use App\Models\Package;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class PackageStatsWidget extends BaseWidget
{
    // Evita que el widget se refresque solo cada 5 segundos
    protected static ?string $pollingInterval = null;

    protected function getStats(): array
    {
        // Uno por sucursal (V4): si no, una oficina vería por un minuto los números de la otra
        $d = Cache::remember('dashboard.stats.' . (\App\Services\Sucursales::filtro() ?? 'todas'), 60, function () {
            $inicioMes = now()->startOfMonth();
            $inicioMesAnterior = now()->subMonthNoOverflow()->startOfMonth();

            // Una sola consulta para los últimos 7 días (hoy + tendencia)
            $porDia = Package::query()
                ->where('created_at', '>=', today()->subDays(6))
                ->selectRaw('DATE(created_at) as dia, COUNT(*) as total, SUM(costo_almacenaje) as costo')
                ->groupBy('dia')
                ->get()
                ->keyBy('dia');

            $filaHoy = $porDia->get(today()->toDateString());

            return [
                'hoy'         => (int) ($filaHoy?->total ?? 0),
                'costoHoy'    => (float) ($filaHoy?->costo ?? 0),
                'tendencia'   => collect(range(6, 0))
                    ->map(fn ($n) => (int) ($porDia->get(today()->subDays($n)->toDateString())?->total ?? 0))
                    ->all(),
                'mes'         => Package::where('created_at', '>=', $inicioMes)->count(),
                'mesAnterior' => Package::where('created_at', '>=', $inicioMesAnterior)
                    ->where('created_at', '<', $inicioMes)
                    ->count(),
                'pendientes'  => Package::where('estado', 'pendiente')->count(),
            ];
        });

        $diferencia = $d['mesAnterior'] > 0
            ? (int) round((($d['mes'] - $d['mesAnterior']) / $d['mesAnterior']) * 100)
            : ($d['mes'] > 0 ? 100 : 0);

        $descripcionComparacion = $diferencia >= 0
            ? "+{$diferencia}% vs. mes anterior"
            : "{$diferencia}% vs. mes anterior";

        return [
            Stat::make('Paquetes hoy', $d['hoy'])
                ->description('Bs. ' . number_format($d['costoHoy'], 2) . ' en almacenaje')
                ->descriptionIcon('heroicon-m-banknotes')
                ->icon('heroicon-o-cube')
                ->chart($d['tendencia'])
                ->color('success'),

            Stat::make('Paquetes este mes', $d['mes'])
                ->description($descripcionComparacion)
                ->descriptionIcon($diferencia >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
                ->icon('heroicon-o-archive-box')
                ->color($diferencia >= 0 ? 'success' : 'danger'),

            Stat::make('Pendientes de recoger', $d['pendientes'])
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