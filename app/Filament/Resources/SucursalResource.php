<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SucursalResource\Pages\ListSucursales;
use App\Models\Bitacora;
use App\Models\Sucursal;
use App\Services\Sucursales;
use App\Support\Permisos;
use Closure;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * Administración → Sucursales (V4, 21 de diciembre, a pedido de Franz): la dirección, la ubicación, los celulares y el
 * horario de cada oficina (App\Services\Sucursales). Lo de la principal (Cochabamba) llega al sitio, los tickets, los
 * mensajes de WhatsApp y el mapa sin tocar código. El horario se carga por tramos y la frase y el texto del ticket se
 * arman solos. La ve y la cambia el administrador; cada cambio va a la bitácora. Una sucursal no se borra: se apaga.
 */
class SucursalResource extends Resource
{
    protected static ?string $model = Sucursal::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationGroup = 'Administración';

    protected static ?string $navigationLabel = 'Sucursales';

    protected static ?string $modelLabel = 'sucursal';

    protected static ?string $pluralModelLabel = 'sucursales';

    protected static ?string $slug = 'sucursales';

    protected static ?int $navigationSort = 80;

    /** Las horas que se eligen para abrir y cerrar: cada media hora, de 6:00 a 23:00. */
    private const DESDE = 6;

    private const HASTA = 23;

    /** La ve todo administrador; el de una sucursal, solo la suya y sin cambiarla (V4, parte 4a). */
    public static function canViewAny(): bool
    {
        return Permisos::esAdmin();
    }

    public static function getEloquentQuery(): Builder
    {
        $usuario = auth()->user();

        return parent::getEloquentQuery()
            ->when(! Permisos::esAdminGeneral() && $usuario !== null, fn (Builder $q) => $q->whereKey($usuario->sucursal_id));
    }

    public static function canCreate(): bool
    {
        return Permisos::puede(Permisos::SUCURSALES);
    }

    public static function canEdit(Model $record): bool
    {
        return Permisos::puede(Permisos::SUCURSALES);
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function form(Form $form): Form
    {
        $dias = collect(Sucursales::DIAS)->map(fn (array $dia): string => $dia[1])->all();

        return $form->schema([
            Section::make('Dónde está')
                ->schema([
                    TextInput::make('nombre')
                        ->label('Nombre')
                        ->helperText('Así se llama en el sistema. Por ejemplo, «Quillacollo».')
                        ->required()
                        ->maxLength(60),
                    TextInput::make('ciudad')->label('Ciudad')->required()->maxLength(60),
                    TextInput::make('departamento')->label('Departamento')->required()->maxLength(60),
                    TextInput::make('direccion')
                        ->label('Dirección')
                        ->helperText('En una frase, para el sitio y WhatsApp. Por ejemplo, «Calle Colombia #235, entre calles Baptista y España».')
                        ->maxLength(160),
                    TextInput::make('direccion_ticket')
                        ->label('Dirección en el ticket')
                        ->helperText('Más corta, para el encabezado del ticket. Por ejemplo, «Calle Colombia #235 (Baptista y España)».')
                        ->maxLength(48),
                    TextInput::make('direccion_corta')
                        ->label('Dirección corta')
                        ->helperText('Solo la calle y el número: va en una línea con el celular. Por ejemplo, «Calle Colombia #235».')
                        ->maxLength(30),
                    // Un solo campo para pegar lo que da Google Maps («-17.391183, -66.157566»): se guarda en lat y lng
                    TextInput::make('ubicacion')
                        ->label('Ubicación en el mapa')
                        ->placeholder('-17.391183, -66.157566')
                        ->helperText('En Google Maps, mantén apretado el lugar de la oficina y copia los dos números que salen arriba.')
                        ->afterStateHydrated(function (TextInput $component, ?Sucursal $record): void {
                            if ($record?->lat !== null && $record?->lng !== null) {
                                $component->state($record->lat . ', ' . $record->lng);
                            }
                        })
                        ->rule(fn (): Closure => function (string $attribute, $value, Closure $fail): void {
                            if (filled($value) && self::coordenadas((string) $value) === null) {
                                $fail('Pega los dos números de Google Maps, separados por una coma: «-17.391183, -66.157566».');
                            }
                        })
                        ->live(onBlur: true),
                    Placeholder::make('ver_mapa')
                        ->label('')
                        ->content(function (Get $get): string|HtmlString {
                            $punto = self::coordenadas((string) $get('ubicacion'));

                            return $punto !== null
                                ? new HtmlString('<a href="' . e(Sucursales::mapaUrl($punto[0], $punto[1])) . '" target="_blank" rel="noopener" class="text-primary-600 underline">Ver en Google Maps</a>')
                                : '';
                        }),
                ])
                ->columns(1),

            Section::make('Contacto')
                ->schema([
                    TextInput::make('whatsapp')
                        ->label('WhatsApp de la oficina')
                        ->helperText('El que atiende una persona: 8 cifras, sin el 591. El del sistema se configura aparte.')
                        ->tel()
                        ->regex('/^\d{7,8}$/')
                        ->validationMessages(['regex' => 'Escribe solo las 8 cifras, sin el 591 ni espacios.']),
                    TagsInput::make('telefonos')
                        ->label('Celulares para consultas')
                        ->helperText('Escribe uno y aprieta Enter. El primero va en el ticket.')
                        ->placeholder('Otro celular')
                        ->nestedRecursiveRules(['regex:/^\d{7,8}$/'])
                        ->validationMessages(['*.regex' => 'Cada celular, solo sus 8 cifras.']),
                ])
                ->columns(1),

            Section::make('Horario')
                ->description('Carga los días y las horas. La frase del sitio y el texto del ticket se arman solos.')
                ->schema([
                    Repeater::make('horarios')
                        ->label('Tramos')
                        ->addActionLabel('Agregar un tramo')
                        ->defaultItems(0)
                        ->reorderable(false)
                        ->schema([
                            // Botones «Lun Mar Mie…» que se prenden con un toque: entran en una fila en la compu y
                            // se acomodan solos en el celular (las casillas salían sin su nombre en la compu)
                            ToggleButtons::make('semana')
                                ->label('Días')
                                ->options($dias)
                                ->multiple()
                                ->inline()
                                ->required()
                                // Un día que no es de la lista se descarta al guardar (tramosDelFormulario)
                                ->validationMessages(['required' => 'Elige al menos un día.'])
                                ->columnSpanFull(),
                            Select::make('abre')->label('Abre')->options(self::horas())->required()->native(true),
                            Select::make('cierra')->label('Cierra')->options(self::horas())->required()->native(true),
                        ])
                        ->columns(2)
                        ->rule(fn (): Closure => function (string $attribute, $value, Closure $fail): void {
                            foreach (Sucursales::problemas(array_values((array) $value)) as $problema) {
                                $fail($problema);
                            }
                        })
                        ->live(),
                    Placeholder::make('asi_queda')
                        ->label('Así queda')
                        ->content(function (Get $get): string|HtmlString {
                            $horarios = self::tramosDelFormulario($get('horarios'));

                            if ($horarios === [] || Sucursales::problemas($horarios) !== []) {
                                return 'Carga los tramos para verlo.';
                            }

                            return new HtmlString('<strong>En el sitio y WhatsApp:</strong> ' . e(Sucursales::frase($horarios))
                                . '<br><strong>En el ticket:</strong> ' . e(Sucursales::corto($horarios)));
                        }),
                ]),

            Toggle::make('activa')
                ->label('Activa')
                ->helperText(fn (?Sucursal $record): string => $record?->principal
                    ? 'Es la principal: siempre está activa.'
                    : 'Apagada, no aparece en ningún lado. Para activarla hacen falta la dirección (las tres), la ubicación, el WhatsApp, un celular y el horario.')
                ->disabled(fn (?Sucursal $record): bool => (bool) $record?->principal)
                ->dehydrated(fn (?Sucursal $record): bool => ! $record?->principal),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->paginated(false)
            // En la compu, en una fila; en el celular, una debajo de otra (Split), sin salirse de la pantalla
            ->columns([
                Split::make([
                    TextColumn::make('nombre')
                        ->label('Sucursal')
                        ->weight('semibold')
                        ->description(fn (Sucursal $record): string => $record->ciudad . ', ' . $record->departamento),
                    TextColumn::make('estado')
                    ->label('Estado')
                    ->badge()
                    ->state(fn (Sucursal $record): string => $record->principal ? 'Principal' : ($record->activa ? 'Activa' : 'No activa'))
                        ->color(fn (string $state): string => match ($state) {
                            'Principal' => 'primary',
                            'Activa' => 'success',
                            default => 'gray',
                        })
                        ->grow(false),
                    Stack::make([
                        TextColumn::make('direccion')
                            ->label('Dirección')
                            ->icon('heroicon-m-map-pin')
                            ->placeholder('Falta la dirección')
                            ->wrap(),
                        TextColumn::make('horario')
                            ->label('Horario')
                            ->icon('heroicon-m-clock')
                            ->color('gray')
                            ->state(fn (Sucursal $record): ?string => (array) $record->horarios !== [] ? Sucursales::corto((array) $record->horarios) : null)
                            ->placeholder('Falta el horario'),
                    ])->space(1),
                ])->from('md'),
            ])
            ->actions([
                EditAction::make()
                    ->modalWidth('2xl')
                    ->mutateFormDataUsing(fn (array $data): array => self::preparar($data))
                    // Guarda y anota en la bitácora lo que cambió (nada, si no cambió nada)
                    ->using(function (Sucursal $record, array $data): Sucursal {
                        abort_unless(Permisos::puede(Permisos::SUCURSALES), 403);
                        self::revisarActivacion($data + $record->only(['principal']), $record);

                        $antes = self::paraLaBitacora($record);
                        $record->fill($data)->save();
                        $despues = self::paraLaBitacora($record->fresh());

                        $cambios = [];
                        foreach ($antes as $campo => $valor) {
                            if ($valor !== $despues[$campo]) {
                                $cambios[] = Bitacora::cambio($campo, $valor, $despues[$campo]);
                            }
                        }

                        if ($cambios !== []) {
                            Bitacora::anotar('ajustes', 'Cambió la sucursal «' . $record->nombre . '»', $record, $cambios);
                        }

                        return $record;
                    })
                    ->successNotificationTitle(fn (Sucursal $record): string => $record->principal
                        ? 'Guardado. El sitio, los tickets y los mensajes ya usan estos datos.'
                        : 'Guardado.'),
            ]);
    }

    /** Lo que llega del formulario, listo para guardar: la ubicación en lat y lng, y los tramos y celulares en listas. */
    public static function preparar(array $data): array
    {
        if (array_key_exists('ubicacion', $data)) {
            $punto = filled($data['ubicacion']) ? self::coordenadas((string) $data['ubicacion']) : null;
            $data['lat'] = $punto[0] ?? null;
            $data['lng'] = $punto[1] ?? null;
            unset($data['ubicacion']);
        }

        if (array_key_exists('horarios', $data)) {
            $data['horarios'] = self::tramosDelFormulario($data['horarios']);
        }

        if (array_key_exists('telefonos', $data)) {
            $data['telefonos'] = array_values(array_unique(array_filter((array) $data['telefonos'], 'filled')));
        }

        return $data;
    }

    /**
     * Una sucursal se activa solo con todo lo que el cliente necesita para encontrarla y escribirle. La principal no se
     * apaga. Si falta algo, no se guarda y se dice qué.
     */
    public static function revisarActivacion(array $data, ?Sucursal $record = null): void
    {
        if ($record?->principal) {
            return;
        }

        if (! ($data['activa'] ?? false)) {
            return;
        }

        $faltan = array_keys(array_filter([
            'la dirección' => blank($data['direccion'] ?? null) || blank($data['direccion_ticket'] ?? null) || blank($data['direccion_corta'] ?? null),
            'la ubicación' => ($data['lat'] ?? null) === null || ($data['lng'] ?? null) === null,
            'el WhatsApp' => blank($data['whatsapp'] ?? null),
            'un celular' => (array) ($data['telefonos'] ?? []) === [],
            'el horario' => (array) ($data['horarios'] ?? []) === [],
        ]));

        if ($faltan !== []) {
            Notification::make()
                ->title('Todavía no se puede activar')
                ->body('Falta ' . self::unir($faltan) . '. Cárgalo y vuelve a activarla.')
                ->danger()
                ->send();

            throw new \Filament\Support\Exceptions\Halt;
        }
    }

    /**
     * Los datos de una sucursal como se leen en la bitácora: «Horario: Lun-Vie 9-19 · Sab 9-17 · Dom 9-14 → …».
     *
     * @return array<string, string>
     */
    public static function paraLaBitacora(?Sucursal $sucursal): array
    {
        $horarios = (array) ($sucursal?->horarios ?? []);

        return [
            'Nombre' => (string) $sucursal?->nombre,
            'Ciudad' => trim($sucursal?->ciudad . ', ' . $sucursal?->departamento, ', '),
            'Dirección' => (string) $sucursal?->direccion,
            'Dirección en el ticket' => (string) $sucursal?->direccion_ticket,
            'Dirección corta' => (string) $sucursal?->direccion_corta,
            'Ubicación' => $sucursal?->lat !== null && $sucursal?->lng !== null ? $sucursal->lat . ', ' . $sucursal->lng : '',
            'WhatsApp' => (string) $sucursal?->whatsapp,
            'Celulares' => implode(', ', (array) ($sucursal?->telefonos ?? [])),
            'Horario' => $horarios !== [] ? Sucursales::corto($horarios) : '',
            'Activa' => $sucursal?->activa ? 'Sí' : 'No',
        ];
    }

    /** «-17.391183, -66.157566» → [-17.391183, -66.157566]; cualquier otra cosa, null. */
    public static function coordenadas(string $texto): ?array
    {
        if (! preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $texto, $m)) {
            return null;
        }

        [$lat, $lng] = [(float) $m[1], (float) $m[2]];

        return abs($lat) <= 90 && abs($lng) <= 180 ? [$lat, $lng] : null;
    }

    /** Los tramos del formulario (con las claves que pone el repetidor) como lista, en el orden de la semana. */
    private static function tramosDelFormulario(mixed $estado): array
    {
        return array_values(array_filter(array_map(function ($tramo): ?array {
            if (! is_array($tramo) || blank($tramo['abre'] ?? null) || blank($tramo['cierra'] ?? null)) {
                return null;
            }

            $semana = array_values(array_intersect(array_keys(Sucursales::DIAS), (array) ($tramo['semana'] ?? [])));

            return ['semana' => $semana, 'abre' => (string) $tramo['abre'], 'cierra' => (string) $tramo['cierra']];
        }, array_values((array) $estado))));
    }

    /** "06:00" => "6:00", cada media hora. */
    private static function horas(): array
    {
        $horas = [];

        for ($h = self::DESDE; $h <= self::HASTA; $h++) {
            foreach (['00', '30'] as $m) {
                $horas[sprintf('%02d:%s', $h, $m)] = $h . ':' . $m;
            }
        }

        return $horas;
    }

    /** «a», «a y b», «a, b y c». */
    private static function unir(array $partes): string
    {
        $ultima = array_pop($partes);

        return $partes === [] ? (string) $ultima : implode(', ', $partes) . ' y ' . $ultima;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSucursales::route('/'),
        ];
    }
}
