<?php

namespace App\Filament\Pages;

use App\Services\CobroDomicilio;
use App\Services\RutaPorCalle;
use App\Services\TarifaDomicilio;
use Filament\Actions\Action;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\View;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * La tarifa del domicilio: base + precio por km por calle, con un mínimo y una cobertura
 * (mira App\Services\TarifaDomicilio). El mapa de la derecha sirve para probarla: al tocar un punto
 * se calcula su ruta por calle y su precio con los montos que estén escritos, aunque no se hayan guardado.
 */
class ZonasDomicilio extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-map';

    protected static ?string $navigationGroup = 'Domicilios';

    protected static ?string $navigationLabel = 'Zonas y precios';

    protected static ?string $title = 'Zonas y precios del domicilio';

    protected static ?string $slug = 'zonas-domicilio';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.zonas-domicilio';

    /** Distancias por calle para los ejemplos de precio debajo de la tarifa. */
    private const EJEMPLOS_KM = [2, 5, 8, 12];

    /** Laravel no trae los mensajes de validación en español: cada campo lleva los suyos. */
    private const MENSAJES = [
        'required' => 'Escribe un número.',
        'numeric' => 'Escribe un número.',
        'min' => 'No puede ser menos de :min.',
        'max' => 'No puede pasar de :max.',
    ];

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
        $bs = fn (string $campo, string $etiqueta, float $max) => TextInput::make($campo)
            ->label($etiqueta)
            ->prefix('Bs')
            ->numeric()
            ->step('any')
            ->minValue(0)
            ->maxValue($max)
            ->required()
            ->live(onBlur: true)
            ->validationMessages(self::MENSAJES);

        return $form
            ->schema([
                Grid::make(['default' => 1, 'lg' => 5])->schema([
                    Section::make('Tarifa por distancia por calle')
                        ->description('Como en una app de viajes: el precio depende del recorrido por las calles desde la oficina, no de la línea recta. Es el precio sugerido al cobrar; quien cobra lo puede cambiar. El almacenaje se cobra aparte.')
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->schema([
                            // Hasta que la guarden, una tarifa de anillos se muestra convertida: que se note
                            Placeholder::make('aviso_anillos')
                                ->hiddenLabel()
                                ->visible(fn (): bool => TarifaDomicilio::vieneDeAnillos())
                                ->content('Estos montos se calcularon a partir de los anillos que tenían, para que los precios no cambien de golpe. Revísalos con los socios y guarda.'),

                            // En fila solo cuando hay lugar: con la vista previa al lado, la columna es angosta
                            Grid::make(['default' => 1, 'sm' => 3, 'lg' => 1, '2xl' => 3])->schema([
                                $bs('base', 'Tarifa base', 500),
                                $bs('por_km', 'Por cada km', 100),
                                $bs('minimo', 'Mínimo', 500),
                            ]),

                            Placeholder::make('ejemplos')
                                ->label('Así queda')
                                ->content(fn (Get $get): string => $this->ejemplos($get)),

                            TextInput::make('cobertura_km')
                                ->label('Cobertura')
                                ->suffix('km por calle')
                                ->helperText('Hasta dónde se lleva con este precio, medido por calle desde la oficina.')
                                ->numeric()
                                ->step('any')
                                ->minValue(0.5)
                                ->maxValue(60)
                                ->required()
                                ->live(onBlur: true)
                                ->validationMessages(self::MENSAJES),

                            Radio::make('fuera_de_zona')
                                ->label('Más lejos que la cobertura')
                                ->options([
                                    'coordinar' => 'A coordinar',
                                    'sin_cobertura' => 'Sin cobertura',
                                ])
                                ->descriptions([
                                    'coordinar' => 'El personal acuerda el precio con el cliente.',
                                    'sin_cobertura' => 'No se hace domicilio; el cliente recoge en la oficina.',
                                ])
                                ->required()
                                ->validationMessages(['required' => 'Elige una opción.'])
                                ->live(),

                            TextInput::make('factor_calle')
                                ->label('Factor de calle, para estimar')
                                ->helperText('Cuando todavía no se calculó la ruta de una dirección, el recorrido se estima con la línea recta por este número: con 1,3, un punto a 2 km en el mapa queda a unos 2,6 km por calle.')
                                ->numeric()
                                ->step('any')
                                ->minValue(1)
                                ->maxValue(2)
                                ->required()
                                ->live(onBlur: true)
                                ->validationMessages(self::MENSAJES),

                            Placeholder::make('ruta')
                                ->label('Distancia por calle')
                                ->content(fn (): string => RutaPorCalle::activa()
                                    ? 'La calcula openrouteservice con los datos de OpenStreetMap. Si un día no responde, se usa la estimación.'
                                    : 'Falta la clave de openrouteservice en el servidor: mientras tanto el recorrido se estima con la línea recta.'),
                        ]),

                    Section::make('Vista previa')
                        ->description('Los anillos son de referencia: el mapa mide en línea recta, así que su precio es aproximado. Toca el mapa para ver la distancia por calle y el precio de cualquier punto.')
                        ->columnSpan(['default' => 1, 'lg' => 3])
                        ->schema([
                            View::make('filament.pages.zonas-domicilio-mapa'),
                        ]),
                ]),
            ])
            ->statePath('data');
    }

    /** "2 km: Bs 10 · 5 km: Bs 12 · …", con los montos que están escritos. */
    private function ejemplos(Get $get): string
    {
        $tarifa = [
            'base' => $get('base'),
            'por_km' => $get('por_km'),
            'minimo' => $get('minimo'),
            'cobertura_km' => $get('cobertura_km'),
            'fuera_de_zona' => $get('fuera_de_zona'),
            'factor_calle' => $get('factor_calle'),
        ];
        $fuera = ($get('fuera_de_zona') === 'sin_cobertura') ? 'sin cobertura' : 'a coordinar';

        return collect(self::EJEMPLOS_KM)
            ->map(function (int $km) use ($tarifa, $fuera): string {
                $precio = TarifaDomicilio::precio($km, $tarifa);

                return $km . ' km: ' . ($precio === null ? $fuera : CobroDomicilio::bs($precio));
            })
            ->join(' · ');
    }

    /**
     * Los anillos de referencia del mapa con los montos que están escritos (aunque no se hayan guardado).
     * No es "Renderless" a propósito: el monto recién escrito viaja en este mismo pedido, y la página
     * tiene que volver a dibujarse para que "Así queda" lo muestre.
     */
    public function vistaPrevia(): array
    {
        return TarifaDomicilio::paraMapa($this->data ?? []);
    }

    /**
     * Distancia y precio de un punto tocado en el mapa, con la tarifa escrita. Pide la ruta por calle
     * (queda guardada: si después un cliente pide un domicilio ahí, ya está). Tampoco es "Renderless",
     * por lo mismo que vistaPrevia().
     */
    public function probar(float $lat, float $lng): array
    {
        $enCochabamba = $lat > -18.0 && $lat < -16.9 && $lng > -66.7 && $lng < -65.6;

        if (! $enCochabamba) {
            return ['ok' => false];
        }

        $s = TarifaDomicilio::sugerir($lat, $lng, true, $this->data ?? []);

        return $s + [
            'ok' => true,
            'clave' => RutaPorCalle::activa(),
            'fuera_de_zona' => ($this->data['fuera_de_zona'] ?? 'coordinar') === 'sin_cobertura' ? 'sin_cobertura' : 'coordinar',
        ];
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('guardar')
                ->label('Guardar tarifa')
                ->submit('guardar'),
        ];
    }

    public function guardar(): void
    {
        TarifaDomicilio::guardar($this->form->getState());

        $this->form->fill(TarifaDomicilio::config());

        Notification::make()
            ->title('Tarifa guardada')
            ->body('Los precios sugeridos usan estos montos desde ahora.')
            ->success()
            ->send();
    }
}
