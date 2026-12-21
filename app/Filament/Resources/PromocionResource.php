<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PromocionResource\Pages\ListPromociones;
use App\Models\Bitacora;
use App\Models\Package;
use App\Models\Promocion;
use App\Services\Promociones;
use App\Support\Domicilio;
use App\Support\Permisos;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * Domicilios → Promociones (30 de noviembre, a pedido de Franz): cada promoción con su descuento, su mensaje y un
 * interruptor. Encendida, «Cobrar» sugiere el precio con el descuento y en Paquetes aparece «Ofrecer promoción»
 * (App\Services\Promociones). Una encendida a la vez. Las arma, cambia y enciende un administrador; caja las ve.
 */
class PromocionResource extends Resource
{
    protected static ?string $model = Promocion::class;

    protected static ?string $navigationIcon = 'heroicon-o-megaphone';

    protected static ?string $navigationLabel = 'Promociones';
    protected static ?string $navigationGroup = 'Configuración';

    protected static ?int $navigationSort = 4;

    protected static ?string $modelLabel = 'promoción';

    protected static ?string $pluralModelLabel = 'promociones';

    protected static ?string $slug = 'domicilios/promociones';

    public static function canViewAny(): bool
    {
        return Permisos::puede(Permisos::VER_AJUSTES);
    }

    public static function canCreate(): bool
    {
        return Permisos::puede(Permisos::CAMBIAR_AJUSTES);
    }

    public static function canEdit(Model $record): bool
    {
        return Permisos::puede(Permisos::CAMBIAR_AJUSTES);
    }

    /** Solo una apagada que nunca se usó: las usadas quedan, para saber cómo les fue. */
    public static function canDelete(Model $record): bool
    {
        return Permisos::puede(Permisos::CAMBIAR_AJUSTES)
            && ! $record->activa
            && ! $record->ofertas()->exists()
            && ! $record->domicilios()->exists();
    }

    /** En el menú, «Encendida» en verde mientras haya una encendida. */
    public static function getNavigationBadge(): ?string
    {
        return Promociones::activa() !== null ? 'Encendida' : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'success';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        $promocion = Promociones::activa();

        return $promocion !== null ? 'Encendida: «' . $promocion->nombre . '»' : null;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            TextInput::make('nombre')
                ->label('Nombre')
                ->helperText('Así aparece en «Cobrar» y en Paquetes, para el personal. Por ejemplo, «Sin micros».')
                ->required()
                ->maxLength(60),
            ToggleButtons::make('tipo')
                ->label('Descuento')
                ->options(Promociones::TIPOS)
                ->default('monto')
                ->inline()
                ->required()
                // ToggleButtons no revisa solo que lo elegido sea una de sus opciones
                ->in(array_keys(Promociones::TIPOS))
                ->validationMessages([
                    'required' => 'Elige el tipo de descuento.',
                    'in' => 'Elige una de las opciones.',
                ])
                ->live(),
            TextInput::make('valor')
                ->label(fn (Get $get): string => $get('tipo') === 'precio' ? 'Precio del domicilio' : 'Cuánto menos')
                ->prefix(fn (Get $get): ?string => $get('tipo') === 'porcentaje' ? null : 'Bs')
                ->suffix(fn (Get $get): ?string => $get('tipo') === 'porcentaje' ? '%' : null)
                ->numeric()
                ->required()
                ->minValue(fn (Get $get): int => $get('tipo') === 'porcentaje' ? 1 : 0)
                ->maxValue(fn (Get $get): int => $get('tipo') === 'porcentaje' ? 100 : 999)
                ->helperText(fn (Get $get): string => match ($get('tipo')) {
                    'porcentaje' => 'Por ejemplo, 30: Bs 15 queda en Bs 10.50. Se redondea a Bs 0.50.',
                    'precio' => 'El mismo precio en todos los tramos, por ejemplo Bs 10. Si un tramo ya cuesta menos, queda el del tramo.',
                    default => 'Por ejemplo, 5: Bs 15 queda en Bs 10 y Bs 20 en Bs 15.',
                })
                ->live(debounce: 400),
            Placeholder::make('asi_queda')
                ->label('Así queda el domicilio')
                ->content(function (Get $get): string|HtmlString {
                    $promocion = self::delFormulario($get);

                    return $promocion !== null
                        ? new HtmlString(collect(Promociones::asiQueda($promocion))->map(fn (string $linea): string => e($linea))->implode('<br>'))
                        : 'Escribe el descuento para verlo.';
                }),
            Textarea::make('mensaje')
                ->label('Mensaje para el cliente')
                ->helperText('Le llega desde el WhatsApp de la oficina, con «Ofrecer promoción» en Paquetes. De «usted». {nombre} se cambia por su primer nombre, {paquete} por el número de su paquete, {precios} por los precios de cada tramo con la promoción («Bs 10, 15 o 20»), {desde} por el más bajo («Bs 10») y {horario} por el horario de atención.')
                ->default(Promociones::MENSAJE_INICIAL)
                ->required()
                ->maxLength(1000)
                ->rows(5)
                ->autosize()
                ->live(debounce: 600),
            Placeholder::make('ejemplo')
                ->label('Así le llega a María Fernández, con el paquete ENB-K3A7UV')
                ->content(function (Get $get): string|HtmlString {
                    $promocion = self::delFormulario($get);

                    if ($promocion === null || blank($get('mensaje'))) {
                        return '—';
                    }

                    $promocion->mensaje = (string) $get('mensaje');
                    $ejemplo = (new Package)->forceFill(['destinatario_nombre' => 'María Fernández', 'codigo' => 'ENB-K3A7UV']);

                    return new HtmlString(nl2br(e(Promociones::mensaje($promocion, $ejemplo))));
                }),
        ])->columns(1);
    }

    /** La promoción como está escrita en el formulario (sin guardar), para «Así queda» y «Así le llega». */
    private static function delFormulario(Get $get): ?Promocion
    {
        if (! array_key_exists((string) $get('tipo'), Promociones::TIPOS) || ! is_numeric($get('valor'))) {
            return null;
        }

        return new Promocion(['tipo' => (string) $get('tipo'), 'valor' => (float) $get('valor')]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount(['ofertas', 'domicilios']))
            ->defaultSort('created_at', 'desc')
            ->paginated(false)
            ->emptyStateHeading('Todavía no hay promociones')
            ->emptyStateDescription('Crea una con «Nueva promoción» y enciéndela cuando haga falta.')
            ->columns([
                TextColumn::make('nombre')
                    ->label('Promoción')
                    ->weight('semibold')
                    ->description(fn (Promocion $record): string => Promociones::descuento($record)),
                // El interruptor: solo el administrador. Encender una apaga la que estaba encendida
                ToggleColumn::make('activa')
                    ->label('Encendida')
                    ->disabled(fn (): bool => ! Permisos::puede(Permisos::CAMBIAR_AJUSTES))
                    ->updateStateUsing(function (Promocion $record, bool $state): bool {
                        abort_unless(Permisos::puede(Permisos::CAMBIAR_AJUSTES), 403);

                        if ($state) {
                            Promociones::encender($record);
                            Notification::make()
                                ->title('Encendiste «' . $record->nombre . '»')
                                ->body('«Cobrar» sugiere el precio con el descuento, y en Paquetes → Retiro en oficina aparece «Ofrecer promoción». Si había otra encendida, se apagó.')
                                ->success()
                                ->send();
                        } else {
                            Promociones::apagar($record);
                            Notification::make()
                                ->title('Apagaste «' . $record->nombre . '»')
                                ->body('El sistema vuelve a cobrar como siempre.')
                                ->success()
                                ->send();
                        }

                        return $state;
                    }),
                TextColumn::make('activada_at')
                    ->label('Encendida desde')
                    ->state(fn (Promocion $record): ?string => $record->activa && $record->activada_at !== null
                        ? 'El ' . Domicilio::fechaLegible($record->activada_at) . ' a las ' . $record->activada_at->format('H:i')
                            . ($record->activadaPor?->name ? ' · ' . $record->activadaPor->name : '')
                        : null)
                    ->placeholder('—'),
                TextColumn::make('ofertas_count')
                    ->label('Se ofreció')
                    ->formatStateUsing(fn ($state): string => (int) $state === 1 ? 'A 1 paquete' : 'A ' . (int) $state . ' paquetes'),
                TextColumn::make('domicilios_count')
                    ->label('Domicilios cobrados')
                    ->formatStateUsing(fn ($state): string => (int) $state === 1 ? '1 domicilio' : (int) $state . ' domicilios'),
            ])
            ->actions([
                EditAction::make()
                    ->modalWidth('xl')
                    // Guarda y anota en la bitácora lo que cambió (nada, si no cambió nada)
                    ->using(function (Promocion $record, array $data): Promocion {
                        $antes = ['nombre' => $record->nombre, 'descuento' => Promociones::descuento($record), 'mensaje' => $record->mensaje];
                        $record->fill($data)->save();

                        $cambios = array_values(array_filter([
                            $antes['nombre'] !== $record->nombre ? Bitacora::cambio('Nombre', $antes['nombre'], $record->nombre) : null,
                            $antes['descuento'] !== Promociones::descuento($record) ? Bitacora::cambio('Descuento', $antes['descuento'], Promociones::descuento($record)) : null,
                            $antes['mensaje'] !== $record->mensaje ? Bitacora::dato('Mensaje', 'cambiado') : null,
                        ]));

                        if ($cambios !== []) {
                            Bitacora::anotar('ajustes', 'Cambió la promoción «' . $record->nombre . '»', $record, $cambios);
                        }

                        Promociones::olvidar();

                        return $record;
                    }),
                DeleteAction::make()
                    ->after(function (Promocion $record): void {
                        Bitacora::anotar('ajustes', 'Borró la promoción «' . $record->nombre . '»', null, [
                            Bitacora::dato('Descuento', Promociones::descuento($record)),
                        ]);
                        Promociones::olvidar();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPromociones::route('/'),
        ];
    }
}
