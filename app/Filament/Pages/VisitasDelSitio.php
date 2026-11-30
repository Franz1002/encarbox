<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\Visitas;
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
 * Las visitas del sitio (App\Services\VisitasSitio; 30 de noviembre, a pedido de Franz): para el período que se elige
 * arriba, como en el reporte de domicilios, cuántas personas entraron a encarbox.org, cuántas veces, qué páginas vieron
 * y de dónde llegaron (TikTok, Google, WhatsApp…). Es un tablero de Filament: cada parte es un widget de
 * app/Filament/Widgets/Visitas. Solo para administradores, como los otros reportes.
 */
class VisitasDelSitio extends Dashboard
{
    use HasFiltersForm;

    protected static string $routePath = 'visitas-del-sitio';

    protected static ?string $title = 'Visitas del sitio';

    protected static ?string $navigationLabel = 'Visitas del sitio';

    protected static ?string $navigationIcon = 'heroicon-o-globe-americas';

    protected static ?string $navigationGroup = 'Reportes';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::VER_REPORTES);
    }

    public function getSubheading(): ?string
    {
        return 'La gente que vio encarbox.org, sin contar los robots ni al personal con la sesión abierta. Sin cookies ni datos de las personas.';
    }

    public function getWidgets(): array
    {
        return [
            Visitas\ResumenVisitas::class,
            Visitas\VisitasPorDiaChart::class,
            Visitas\DeDondeVienen::class,
            Visitas\PaginasMasVistas::class,
        ];
    }

    public function getColumns(): int
    {
        return 2;
    }

    /** El período, como en el reporte de domicilios: se recuerda en la sesión, aparte de los otros. */
    public function filtersForm(Form $form): Form
    {
        return $form->schema([
            Section::make()
                ->schema([
                    Select::make('periodo')
                        ->label('Período')
                        ->options(Periodo::OPCIONES)
                        ->default('ultimos_30')
                        ->selectablePlaceholder(false)
                        ->live(),

                    DatePicker::make('desde')
                        ->label('Desde')
                        ->default(today()->subDays(29))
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
