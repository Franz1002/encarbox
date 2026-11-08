<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\Resumen;
use App\Support\Periodo;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Illuminate\Contracts\Support\Htmlable;

class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    protected static ?string $navigationLabel = 'Inicio';

    public function getTitle(): string|Htmlable
    {
        return auth()->user()?->hasRole('admin') ? 'Resumen del negocio' : 'Inicio';
    }

    public function getColumns(): int
    {
        return 2;
    }

    public function getWidgets(): array
    {
        return [
            Resumen\MiTurnoStats::class,
            Resumen\IngresosStats::class,
            Resumen\OperacionStats::class,
            Resumen\IngresosPorDiaChart::class,
            Resumen\PaquetesPorDiaChart::class,
            Resumen\CustodiaWidget::class,
            Resumen\AtencionWidget::class,
            Resumen\RankingUsuariosWidget::class,
            Resumen\TopRemitentesWidget::class,
        ];
    }

    public function filtersForm(Form $form): Form
    {
        // Los filtros son solo para el administrador
        if (! auth()->user()?->hasRole('admin')) {
            return $form->schema([]);
        }

        return $form->schema([
            Section::make()
                ->schema([
                    Select::make('periodo')
                        ->label('Período')
                        ->options(Periodo::OPCIONES)
                        ->default('mes')
                        ->selectablePlaceholder(false)
                        ->live(),

                    DatePicker::make('desde')
                        ->label('Desde')
                        ->default(today()->startOfMonth())
                        ->maxDate(today())
                        ->visible(fn (Get $get) => $get('periodo') === 'rango')
                        ->live(),

                    DatePicker::make('hasta')
                        ->label('Hasta')
                        ->default(today())
                        ->maxDate(today())
                        ->visible(fn (Get $get) => $get('periodo') === 'rango')
                        ->live(),
                ])
                ->columns(3),
        ]);
    }
}