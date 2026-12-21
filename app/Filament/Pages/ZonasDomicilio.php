<?php

namespace App\Filament\Pages;

use App\Services\CobroDomicilio;
use App\Services\RutaPorCalle;
use App\Services\TarifaDomicilio;
use App\Support\Permisos;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\View;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\HtmlString;

/**
 * La tarifa del domicilio: un precio por tramo de distancia por calle (mira App\Services\TarifaDomicilio).
 * El mapa de la derecha sirve para probarla: al tocar un punto se dibuja su ruta por las calles y se
 * calcula su precio con los tramos que estén escritos, aunque no se hayan guardado.
 */
class ZonasDomicilio extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-map';

    protected static ?string $navigationLabel = 'Zonas y precios';
    protected static ?string $navigationGroup = 'Configuración';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Zonas y precios del domicilio';

    protected static ?string $slug = 'zonas-domicilio';

    protected static string $view = 'filament.pages.zonas-domicilio';

    /** Lo que se edita aquí; el resto de la tarifa (la cobertura) sale de los tramos. */
    private const CAMPOS = ['tramos', 'fuera_de_zona', 'factor_calle'];

    /** Laravel no trae los mensajes de validación en español: cada campo lleva los suyos. */
    private const MENSAJES = [
        'required' => 'Escribe un número.',
        'numeric' => 'Escribe un número.',
        'min' => 'No puede ser menos de :min.',
        'max' => 'No puede pasar de :max.',
    ];

    public ?array $data = [];

    /** La miran administradores y caja; la tarifa la cambia el administrador (App\Support\Permisos). */
    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::VER_AJUSTES);
    }

    public function mount(): void
    {
        $this->form->fill(array_intersect_key(TarifaDomicilio::config(), array_flip(self::CAMPOS)));
    }

    public function form(Form $form): Form
    {
        return $form
            // Caja la mira sin poder cambiarla
            ->disabled(fn (): bool => ! Permisos::puede(Permisos::CAMBIAR_AJUSTES))
            ->schema([
                Grid::make(['default' => 1, 'lg' => 5])->schema([
                    Section::make('Precio por tramos de distancia por calle')
                        ->description('El precio depende del recorrido por las calles desde la oficina, no de la línea recta. Es el precio sugerido al cobrar; quien cobra lo puede cambiar. El almacenaje del paquete se suma aparte.')
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->schema([
                            // Lo guardado era de antes de los tramos: que se note que estos montos son nuevos
                            Placeholder::make('aviso_antes')
                                ->hiddenLabel()
                                ->visible(fn (): bool => TarifaDomicilio::vieneDeAntes())
                                ->content('El precio ahora va por tramos, y ya no con base + precio por km. Estos son los tramos que pidieron los socios: revísalos y guarda.'),

                            Repeater::make('tramos')
                                ->label('Tramos')
                                ->helperText('Cada tramo empieza donde termina el anterior; el primero empieza en la oficina.')
                                ->schema([
                                    TextInput::make('hasta_km')
                                        ->label('Hasta')
                                        ->suffix('km')
                                        ->numeric()
                                        ->step('any')
                                        ->minValue(0.1)
                                        ->maxValue(TarifaDomicilio::MAX_KM)
                                        ->required()
                                        ->live(onBlur: true)
                                        ->validationMessages(self::MENSAJES),
                                    TextInput::make('precio')
                                        ->label('Precio')
                                        ->prefix('Bs')
                                        ->numeric()
                                        ->step('any')
                                        ->minValue(0)
                                        ->maxValue(TarifaDomicilio::MAX_PRECIO)
                                        ->required()
                                        ->live(onBlur: true)
                                        ->validationMessages(self::MENSAJES),
                                ])
                                // De a dos también en el celular: son dos números cortos
                                ->columns(['default' => 2])
                                ->minItems(1)
                                ->maxItems(TarifaDomicilio::MAX_TRAMOS)
                                ->defaultItems(0)
                                ->reorderable(false)
                                ->addActionLabel('Agregar un tramo')
                                ->live()
                                ->validationMessages([
                                    'min' => 'Tiene que haber al menos un tramo.',
                                    'max' => 'No puede haber más de :max tramos.',
                                ])
                                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                    $finales = collect(is_array($value) ? $value : [])
                                        ->map(fn ($t) => is_array($t) && is_numeric($t['hasta_km'] ?? null) ? number_format((float) $t['hasta_km'], 2, '.', '') : null)
                                        ->filter();

                                    if ($finales->count() !== $finales->unique()->count()) {
                                        $fail('Hay dos tramos que terminan en el mismo kilómetro.');
                                    }
                                }),

                            Placeholder::make('asi_queda')
                                ->label('Así queda')
                                ->content(fn (Get $get): HtmlString => $this->asiQueda($get)),

                            Radio::make('fuera_de_zona')
                                ->label('Más lejos que el último tramo')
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
                        ->description('Toca el mapa: se dibuja la ruta por las calles desde la oficina, con su distancia y su precio. Los anillos de "Ver zonas de precio" son solo una referencia: van en línea recta, así que marcan más o menos dónde termina cada tramo.')
                        ->columnSpan(['default' => 1, 'lg' => 3])
                        ->schema([
                            View::make('filament.pages.zonas-domicilio-mapa'),
                        ]),
                ]),
            ])
            ->statePath('data');
    }

    /**
     * Los tramos en palabras, con lo que está escrito (ordenados, como se van a guardar), y cuánto le
     * llega al cliente con el almacenaje de un paquete chico: así lo hablan los socios ("15 + 3").
     */
    private function asiQueda(Get $get): HtmlString
    {
        $tarifa = [
            'tramos' => $get('tramos'),
            'fuera_de_zona' => $get('fuera_de_zona'),
            'factor_calle' => $get('factor_calle'),
        ];
        $lineas = collect(TarifaDomicilio::resumen($tarifa))
            ->map(fn (array $f): string => e($f['tramo']) . ': <strong>' . e($f['precio']) . '</strong>');

        $almacenaje = (float) collect(config('encarbox.sitio.tarifas', []))->min('bs');
        if ($almacenaje > 0) {
            $totales = collect(TarifaDomicilio::tramos($tarifa))
                ->map(fn (array $t): string => CobroDomicilio::bs($t['precio'] + $almacenaje));
            $lineas->push('<span class="text-gray-500 dark:text-gray-400">Con el almacenaje de un paquete de '
                . e(CobroDomicilio::bs($almacenaje)) . ', al cliente le llega: ' . e($totales->join(', ', ' y ')) . '.</span>');
        }

        return new HtmlString($lineas->join('<br>'));
    }

    /**
     * Los anillos de referencia del mapa con los tramos que están escritos (aunque no se hayan guardado).
     * No es "Renderless" a propósito: el monto recién escrito viaja en este mismo pedido, y la página
     * tiene que volver a dibujarse para que "Así queda" lo muestre.
     */
    public function vistaPrevia(): array
    {
        return TarifaDomicilio::paraMapa($this->data ?? []);
    }

    /**
     * Distancia, recorrido y precio de un punto tocado en el mapa, con la tarifa escrita. Al tocarlo se le
     * pide la ruta a openrouteservice con su recorrido por las calles, para dibujarlo: la distancia queda
     * guardada (si después un cliente pide un domicilio ahí, ya está), el recorrido no. Al cambiar un tramo
     * se vuelve a calcular solo el precio, con $recorrido en false: la ruta ya está guardada y no se pide de
     * nuevo. Tampoco es "Renderless", por lo mismo que vistaPrevia().
     */
    public function probar(float $lat, float $lng, bool $recorrido = true): array
    {
        $enCochabamba = $lat > -18.0 && $lat < -16.9 && $lng > -66.7 && $lng < -65.6;

        if (! $enCochabamba) {
            return ['ok' => false];
        }

        $ruta = $recorrido ? RutaPorCalle::conRecorrido($lat, $lng) : null;
        // Aquí no se pide nada afuera: la distancia ya quedó guardada, o no se pudo y se estima
        $s = TarifaDomicilio::sugerir($lat, $lng, false, $this->data ?? []);

        return $s + [
            'ok' => true,
            'clave' => RutaPorCalle::activa(),
            'recorrido' => $ruta['recorrido'] ?? [],
            'fuera_de_zona' => ($this->data['fuera_de_zona'] ?? 'coordinar') === 'sin_cobertura' ? 'sin_cobertura' : 'coordinar',
            'tramo_texto' => $s['tramo'] !== null
                ? 'Tramo de ' . TarifaDomicilio::km($s['tramo']['desde_km']) . ' a ' . TarifaDomicilio::km($s['tramo']['hasta_km']) . ' km'
                : null,
        ];
    }

    protected function getFormActions(): array
    {
        // Caja la mira, sin guardar
        if (! Permisos::puede(Permisos::CAMBIAR_AJUSTES)) {
            return [];
        }

        return [
            Action::make('guardar')
                ->label('Guardar tarifa')
                ->submit('guardar'),
        ];
    }

    public function guardar(): void
    {
        if (! Permisos::puede(Permisos::CAMBIAR_AJUSTES)) {
            Notification::make()->title('Solo un administrador puede cambiar esto')->warning()->send();

            return;
        }

        TarifaDomicilio::guardar($this->form->getState());

        // Vuelven ordenados por distancia, que es como quedaron guardados
        $this->form->fill(array_intersect_key(TarifaDomicilio::config(), array_flip(self::CAMPOS)));

        Notification::make()
            ->title('Tarifa guardada')
            ->body('Los precios sugeridos usan estos tramos desde ahora.')
            ->success()
            ->send();
    }
}
