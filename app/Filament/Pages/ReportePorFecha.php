<?php

namespace App\Filament\Pages;

use App\Models\Package;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

class ReportePorFecha extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';
    protected static ?string $navigationLabel = 'Reporte por fechas';
    protected static ?string $title = 'Reporte por fechas';

    protected static string $view = 'filament.pages.reporte-por-fecha';

    public string $desde = '';
    public string $hasta = '';

    public ?int $totalPaquetes = null;
    public ?float $totalRecaudado = null;
    public ?int $totalEntregados = null;
    public ?int $totalPendientes = null;

    public function mount(): void
    {
        $this->desde = now()->startOfMonth()->format('Y-m-d');
        $this->hasta = now()->format('Y-m-d');
        $this->generar();
    }

    public function generar(): void
    {
        $query = Package::whereDate('created_at', '>=', $this->desde)
            ->whereDate('created_at', '<=', $this->hasta);

        $this->totalPaquetes = (clone $query)->count();
        $this->totalRecaudado = (clone $query)->sum('costo_almacenaje');
        $this->totalEntregados = (clone $query)->where('estado', 'entregado')->count();
        $this->totalPendientes = (clone $query)->where('estado', 'pendiente')->count();
    }

    public static function canAccess(): bool
    {
        return Auth::user()->hasRole('admin');
    }
}