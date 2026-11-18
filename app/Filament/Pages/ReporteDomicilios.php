<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\Domicilios;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Pages\Dashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;

/**
 * El reporte de domicilios (App\Services\ReporteDomicilios; parte 6 del plan, aprobado por Franz el 18 de
 * noviembre): para el período que se elige arriba, como en Inicio, cuántos se entregaron, lo cobrado, cuántos
 * llegaron el día que se le dijo al cliente y cuántos "no estaba"; por día, por distancia, por repartidor y en el
 * mapa. Es un segundo tablero de Filament: cada parte es un widget de app/Filament/Widgets/Domicilios. Solo para
 * administradores, porque compara a los repartidores entre sí.
 */
class ReporteDomicilios extends Dashboard
{
    use HasFiltersForm;

    protected static string $routePath = 'reporte-domicilios';

    protected static ?string $title = 'Reporte de domicilios';

    protected static ?string $navigationLabel = 'Reporte de domicilios';

    protected static ?string $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static ?string $navigationGroup = 'Domicilios';

    protected static ?int $navigationSort = 4;

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::VER_REPORTES);
    }

    public function getWidgets(): array
    {
        return [
            Domicilios\ResumenStats::class,
            Domicilios\EntregasPorDiaChart::class,
            Domicilios\PorDistancia::class,
            Domicilios\PorRepartidor::class,
            Domicilios\MapaEntregas::class,
        ];
    }

    public function getColumns(): int
    {
        return 2;
    }

    /** El período, como en Inicio: se recuerda en la sesión, aparte del de Inicio. */
    public function filtersForm(Form $form): Form
    {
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
