<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\Resumen;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Inicio: el «Resumen del negocio». Desde el 2 de diciembre, a pedido de Franz, administradores y caja ven lo mismo
 * (Permisos::VER_RESUMEN): arriba «Hoy en la oficina», con lo de hoy entre todos, y debajo el resumen del período que se
 * elige. Hasta ese día, caja veía solo «Tu turno de hoy», con lo suyo. El repartidor no tiene Inicio: va a Mi ruta.
 */
class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    protected static ?string $navigationLabel = 'Inicio';
    protected static ?int $navigationSort = 0;

    /** El repartidor empieza en Mi ruta: este inicio (el turno, los cobros) no es para él. */
    public static function shouldRegisterNavigation(): bool
    {
        return Permisos::puede(Permisos::REGISTRAR);
    }

    public function mount(): void
    {
        if (! Permisos::puede(Permisos::REGISTRAR) && MiRuta::canAccess()) {
            $this->redirect(MiRuta::getUrl());
        }
    }

    public function getTitle(): string|Htmlable
    {
        return 'Resumen del negocio';
    }

    public function getColumns(): int
    {
        return 2;
    }

    public function getWidgets(): array
    {
        return [
            Resumen\HoyEnLaOficina::class,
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
        // El período lo eligen quienes ven el resumen: administradores y caja
        if (! Permisos::puede(Permisos::VER_RESUMEN)) {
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