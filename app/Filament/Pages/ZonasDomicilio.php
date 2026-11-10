<?php

namespace App\Filament\Pages;

use App\Services\TarifaDomicilio;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\View;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class ZonasDomicilio extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-map';

    protected static ?string $navigationGroup = 'Domicilios';

    protected static ?string $navigationLabel = 'Zonas y precios';

    protected static ?string $title = 'Zonas de domicilio';

    protected static ?string $slug = 'zonas-domicilio';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.zonas-domicilio';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole('admin') ?? false;
    }

    public function mount(): void
    {
        $this->form->fill(TarifaDomicilio::config());
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Grid::make(['default' => 1, 'lg' => 5])->schema([
                    Section::make('Precios por distancia')
                        ->description('Cada anillo va desde el anterior hasta su distancia, en línea recta desde la oficina. El almacenaje se cobra aparte.')
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->schema([
                            Repeater::make('anillos')
                                ->hiddenLabel()
                                ->schema([
                                    TextInput::make('hasta_km')
                                        ->label('Hasta')
                                        ->suffix('km')
                                        ->numeric()
                                        ->step('any')
                                        ->minValue(0.5)
                                        ->maxValue(30)
                                        ->required(),
                                    TextInput::make('precio')
                                        ->label('Precio')
                                        ->prefix('Bs')
                                        ->numeric()
                                        ->step('any')
                                        ->minValue(0)
                                        ->maxValue(500)
                                        ->required(),
                                ])
                                ->columns(2)
                                ->minItems(1)
                                ->maxItems(TarifaDomicilio::MAX_ANILLOS)
                                ->reorderable(false)
                                ->addActionLabel('Agregar anillo')
                                ->rules([
                                    fn (): Closure => function (string $attribute, $value, Closure $fail) {
                                        $anillos = collect($value)
                                            ->map(fn ($a) => ['km' => (float) ($a['hasta_km'] ?? 0), 'bs' => (float) ($a['precio'] ?? 0)])
                                            ->sortBy('km')
                                            ->values();

                                        if ($anillos->pluck('km')->duplicates()->isNotEmpty()) {
                                            $fail('Dos anillos tienen la misma distancia.');

                                            return;
                                        }

                                        foreach ($anillos as $i => $a) {
                                            if ($i > 0 && $a['bs'] < $anillos[$i - 1]['bs']) {
                                                $fail('Un anillo más lejano no puede costar menos que uno más cercano.');

                                                return;
                                            }
                                        }
                                    },
                                ]),

                            Radio::make('fuera_de_zona')
                                ->label('Más lejos del último anillo')
                                ->options([
                                    'coordinar' => 'A coordinar',
                                    'sin_cobertura' => 'Sin cobertura',
                                ])
                                ->descriptions([
                                    'coordinar' => 'El personal acuerda el precio con el cliente.',
                                    'sin_cobertura' => 'No se hace domicilio; el cliente recoge en la oficina.',
                                ])
                                ->required(),

                            TextInput::make('factor_calle')
                                ->label('Factor de calle')
                                ->helperText('Las calles no van en línea recta: con 1,3, un punto a 2 km en el mapa queda a unos 2,6 km de recorrido. Solo es informativo; el precio sale del anillo.')
                                ->numeric()
                                ->step('any')
                                ->minValue(1)
                                ->maxValue(2)
                                ->required(),
                        ]),

                    Section::make('Vista previa')
                        ->description('Los anillos cambian mientras editas. Toca el mapa para ver la distancia y el precio de cualquier punto.')
                        ->columnSpan(['default' => 1, 'lg' => 3])
                        ->schema([
                            View::make('filament.pages.zonas-domicilio-mapa'),
                        ]),
                ]),
            ])
            ->statePath('data');
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('guardar')
                ->label('Guardar zonas')
                ->submit('guardar'),
        ];
    }

    public function guardar(): void
    {
        $datos = $this->form->getState();

        TarifaDomicilio::guardar(
            $datos['anillos'] ?? [],
            $datos['fuera_de_zona'],
            (float) $datos['factor_calle'],
        );

        $this->form->fill(TarifaDomicilio::config());

        Notification::make()
            ->title('Zonas guardadas')
            ->body('Los precios nuevos se usan desde ahora.')
            ->success()
            ->send();
    }
}