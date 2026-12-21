<?php

namespace App\Filament\Resources;

use App\Filament\Resources\IncidenciaResource\Pages;
use App\Models\Incidencia;
use App\Models\Package;
use App\Services\Incidencias;
use App\Support\Permisos;
use Closure;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Actions\Action as AccionDeAviso;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\MaxWidth;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Incidencias (parte 6 del plan; lo aprobó Franz el 18 de noviembre): los problemas con un paquete, las abiertas
 * primero, con un número rojo en el menú mientras haya abiertas. Las ven administradores y caja; resolverlas
 * (escribir cómo se resolvió) es de los administradores. Aquí no se anotan: se anotan desde el paquete, en Paquetes o
 * en el Mapa de domicilios, y el repartidor desde Mi ruta (los campos y el guardado son los de aquí: campos() y
 * anotarDesdeFormulario()). La lógica está en App\Services\Incidencias.
 */
class IncidenciaResource extends Resource
{
    protected static ?string $model = Incidencia::class;

    protected static ?string $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?string $navigationLabel = 'Incidencias';
    protected static ?string $navigationGroup = 'Reportes';

    protected static ?int $navigationSort = 4;

    protected static ?string $modelLabel = 'incidencia';

    protected static ?string $pluralModelLabel = 'incidencias';

    protected static ?string $slug = 'incidencias';

    // Después de Paquetes y Vendedores, que no tienen orden y van primero

    /**
     * Cada oficina ve las incidencias de sus paquetes (V4, parte 4b; Franz eligió 1A). El filtro del paquete hace el
     * trabajo dentro de whereHas; una incidencia sin paquete (se borró) la ve solo quien mira todas.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->when(\App\Services\Sucursales::filtro() !== null, fn (Builder $q) => $q->whereHas('paquete'));
    }

    public static function canViewAny(): bool
    {
        return Permisos::puede(Permisos::VER_INCIDENCIAS);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /** En el menú, en rojo: cuántas siguen abiertas. Sin abiertas, nada. */
    public static function getNavigationBadge(): ?string
    {
        $abiertas = Incidencias::abiertas();

        return $abiertas > 0 ? (string) $abiertas : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Incidencias abiertas';
    }

    public static function table(Table $table): Table
    {
        return $table
            // El paquete entero: el detalle ("Ver") usa esta misma fila y muestra también el remitente y la descripción
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['paquete', 'anotadaPor:id,name', 'resueltaPor:id,name']))
            // Primero las abiertas; dentro de cada grupo, las más nuevas arriba
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw('CASE WHEN estado = ? THEN 0 ELSE 1 END', [Incidencia::ABIERTA])
                ->orderByDesc('created_at')
                ->orderByDesc('id'))
            // En la computadora, una columna por dato; en el celular, todo junto en una (fila-celular), para que el
            // estado se vea sin mover la tabla de costado. Las de la computadora siguen buscando también en el celular
            ->columns([
                Tables\Columns\ViewColumn::make('celular')
                    ->label('Incidencia')
                    ->view('filament.incidencias.fila-celular')
                    ->hiddenFrom('md'),

                // El código queda aunque el paquete se haya borrado
                Tables\Columns\TextColumn::make('codigo')
                    ->label('Paquete')
                    ->description(fn (Incidencia $record): string => $record->paquete?->destinatario_nombre ?? 'El paquete se borró')
                    ->fontFamily(FontFamily::Mono)
                    ->badge()
                    ->color('gray')
                    ->extraAttributes(['class' => 'eb-code-badge'])
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $q): Builder => $q
                        ->where('codigo', 'like', '%' . $search . '%')
                        ->orWhereHas('paquete', fn (Builder $p): Builder => $p->where('destinatario_nombre', 'like', '%' . $search . '%'))))
                    ->visibleFrom('md'),

                // El problema y, debajo, qué pasó (lo largo se lee entero en "Ver")
                Tables\Columns\TextColumn::make('tipo')
                    ->label('Problema')
                    ->formatStateUsing(fn (Incidencia $record): string => $record->tipoTexto())
                    ->description(fn (Incidencia $record): string => Str::limit($record->descripcion, 140))
                    ->weight(FontWeight::Medium)
                    ->wrap()
                    ->extraAttributes(['style' => 'min-width: 14rem'])
                    ->searchable(['descripcion'])
                    ->visibleFrom('md'),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Anotada')
                    ->formatStateUsing(fn (Incidencia $record): string => Incidencias::cuando($record->created_at))
                    ->description(fn (Incidencia $record): string => collect([$record->anotadaPor ? 'Por ' . $record->anotadaPor->name : null, Incidencias::quienAviso($record)])->filter()->implode('. '))
                    ->wrap()
                    // Ancha para que el día y la hora entren en una línea (el ancho incluye el margen de la celda)
                    ->extraAttributes(['style' => 'min-width: 13.5rem'])
                    ->visibleFrom('md'),

                // Resuelta: debajo, cómo se resolvió
                Tables\Columns\TextColumn::make('estado')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === Incidencia::ABIERTA ? 'Abierta' : 'Resuelta')
                    ->color(fn (string $state): string => $state === Incidencia::ABIERTA ? 'danger' : 'success')
                    ->icon(fn (string $state): string => $state === Incidencia::ABIERTA ? 'heroicon-m-exclamation-circle' : 'heroicon-m-check-circle')
                    ->description(fn (Incidencia $record): ?string => $record->abierta() ? null : Str::limit((string) $record->resolucion, 120))
                    ->wrap()
                    ->extraAttributes(['style' => 'min-width: 9rem'])
                    ->visibleFrom('md'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('estado')
                    ->label('Estado')
                    ->options([Incidencia::ABIERTA => 'Abiertas', Incidencia::RESUELTA => 'Resueltas']),
                Tables\Filters\SelectFilter::make('tipo')
                    ->label('Problema')
                    ->options(Incidencia::TIPOS),
            ])
            ->actions([
                // En el celular, solo con su ícono (eb-accion-corta, en css/app-movil.css): con su texto no entraba
                static::accionResolver()->extraAttributes(['class' => 'eb-accion-corta']),

                Tables\Actions\ActionGroup::make([
                    // El detalle, con las fotos. Es también lo que se abre al tocar la fila
                    Tables\Actions\ViewAction::make()
                        ->label('Ver')
                        ->modalHeading(fn (Incidencia $record): string => $record->tipoTexto() . ' · ' . $record->codigo)
                        ->modalWidth(MaxWidth::TwoExtraLarge)
                        ->modalAutofocus(false)
                        ->slideOver(),

                    // A la lista de Paquetes, buscando este código: ahí está su detalle y sus acciones
                    Tables\Actions\Action::make('ver_paquete')
                        ->label('Ver el paquete')
                        ->icon('heroicon-m-rectangle-stack')
                        ->visible(fn (Incidencia $record): bool => $record->paquete !== null && PackageResource::canViewAny())
                        ->url(fn (Incidencia $record): string => PackageResource::getUrl('index', ['tableSearch' => $record->codigo])),

                    static::accionReabrir(),
                ])
                    ->label('Más acciones')
                    ->tooltip('Más acciones')
                    ->color('gray'),
            ])
            ->recordUrl(null)
            ->searchPlaceholder('Código, nombre o qué pasó…')
            ->paginated([25, 50, 100])
            ->emptyStateHeading('No hay incidencias')
            ->emptyStateDescription('Se anotan desde el paquete: en Paquetes, en los tres puntos de su fila, o en la ficha del Mapa de domicilios. El repartidor, desde Mi ruta.')
            ->emptyStateIcon('heroicon-o-exclamation-triangle');
    }

    /** El detalle ("Ver"): qué pasó, con sus fotos; si ya está resuelta, cómo se resolvió; y el paquete. */
    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Incidencia')
                ->schema(static::entradas())
                ->columns(2),

            Infolists\Components\Section::make('Paquete')
                ->schema([
                    Infolists\Components\TextEntry::make('codigo')
                        ->label('Código')
                        ->fontFamily(FontFamily::Mono)
                        ->url(fn (Incidencia $record): ?string => $record->paquete !== null && PackageResource::canViewAny()
                            ? PackageResource::getUrl('index', ['tableSearch' => $record->codigo])
                            : null),
                    Infolists\Components\TextEntry::make('paquete.destinatario_nombre')
                        ->label('Destinatario')
                        ->placeholder('El paquete se borró'),
                    Infolists\Components\TextEntry::make('paquete.remitente_nombre')
                        ->label('Remitente')
                        ->placeholder('—'),
                    Infolists\Components\TextEntry::make('paquete.descripcion')
                        ->label('Descripción')
                        ->placeholder('—'),
                ])
                ->columns(2),
        ]);
    }

    /**
     * Lo de una incidencia: el problema, qué pasó, quién avisó, cuándo y quién la anotó, sus fotos y, si ya está
     * resuelta, cómo. En su detalle y en el del paquete (PackageResource::infolist, una debajo de la otra).
     */
    public static function entradas(): array
    {
        $resuelta = fn (Incidencia $record): bool => ! $record->abierta();

        return [
            Infolists\Components\TextEntry::make('tipo')
                ->label('Problema')
                ->state(fn (Incidencia $record): string => $record->tipoTexto())
                ->weight(FontWeight::SemiBold),
            Infolists\Components\TextEntry::make('estado')
                ->label('Estado')
                ->badge()
                ->formatStateUsing(fn (string $state): string => $state === Incidencia::ABIERTA ? 'Abierta' : 'Resuelta')
                ->color(fn (string $state): string => $state === Incidencia::ABIERTA ? 'danger' : 'success'),
            Infolists\Components\TextEntry::make('descripcion')
                ->label('Qué pasó')
                ->columnSpanFull(),
            Infolists\Components\TextEntry::make('aviso')
                ->label('Quién avisó')
                ->state(fn (Incidencia $record): string => Incidencias::quienAviso($record)),
            Infolists\Components\TextEntry::make('anotada')
                ->label('Anotada')
                ->state(fn (Incidencia $record): string => Incidencias::anotada($record)),
            // Las fotos, chicas, una al lado de la otra; cada una se abre en grande en otra pestaña
            Infolists\Components\ViewEntry::make('fotos')
                ->label('Fotos')
                ->view('filament.incidencias.fotos')
                ->columnSpanFull()
                ->visible(fn (Incidencia $record): bool => Incidencias::urlsFotos($record) !== []),
            Infolists\Components\TextEntry::make('resolucion')
                ->label('Cómo se resolvió')
                ->columnSpanFull()
                ->visible($resuelta),
            Infolists\Components\TextEntry::make('resuelta')
                ->label('Resuelta')
                ->state(fn (Incidencia $record): ?string => Incidencias::resuelta($record))
                ->visible($resuelta),
        ];
    }

    /**
     * Los campos para anotar una incidencia. Los mismos en Paquetes, en el Mapa de domicilios y en Mi ruta.
     * Las fotos no van a la carpeta pública: storeFiles(false) y una regla propia (mira docs/trampas.md).
     */
    public static function campos(): array
    {
        return [
            Forms\Components\Radio::make('tipo')
                ->label('Problema')
                ->options(Incidencia::TIPOS)
                ->columns(['sm' => 2])
                ->required()
                // Radio y ToggleButtons no revisan solos que lo elegido sea una de sus opciones
                ->in(array_keys(Incidencia::TIPOS))
                ->validationMessages([
                    'required' => 'Elige el problema.',
                    'in' => 'Elige una de las opciones.',
                ]),

            Forms\Components\ToggleButtons::make('aviso')
                ->label('¿Quién avisó?')
                ->options(Incidencia::AVISOS)
                ->inline()
                ->required()
                ->in(array_keys(Incidencia::AVISOS))
                ->validationMessages([
                    'required' => 'Elige quién avisó.',
                    'in' => 'Elige una de las opciones.',
                ]),

            Forms\Components\Textarea::make('descripcion')
                ->label('Qué pasó')
                ->placeholder('Por ejemplo: la caja llegó mojada y la ropa de adentro está manchada.')
                ->rows(3)
                ->required()
                ->maxLength(Incidencias::MAX_TEXTO)
                ->validationMessages([
                    'required' => 'Escribe qué pasó.',
                    'max' => 'Puede tener hasta ' . Incidencias::MAX_TEXTO . ' letras.',
                ]),

            // El navegador achica y endereza la foto antes de subirla. Los datos de la cámara (a veces, dónde se tomó) se
            // los quita Incidencias al guardarla
            Forms\Components\FileUpload::make('fotos')
                ->label('Fotos (opcional)')
                ->helperText('Hasta ' . Incidencias::MAX_FOTOS . ' fotos del paquete o del problema. Las ven los administradores y caja.')
                ->multiple()
                ->maxFiles(Incidencias::MAX_FOTOS)
                ->storeFiles(false)
                // Esta revisión va primero para que el aviso salga en claro y en español
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value instanceof UploadedFile && ($problema = Incidencias::problemaFoto($value))) {
                        $fail($problema);
                    }
                })
                ->acceptedFileTypes(array_keys(Incidencias::TIPOS_FOTO))
                ->imageResizeMode('contain')
                ->imageResizeTargetWidth((string) Incidencias::LADO_FOTO)
                ->imageResizeTargetHeight((string) Incidencias::LADO_FOTO)
                ->imageResizeUpscale(false)
                ->panelLayout('grid'),
        ];
    }

    /**
     * Anota la incidencia con lo que llegó del formulario y avisa cómo fue. Null si no se pudo: el aviso dice por qué
     * y quien llama deja la ventana abierta, con lo escrito, para volver a intentarlo.
     */
    public static function anotarDesdeFormulario(Package $paquete, array $data): ?Incidencia
    {
        try {
            $incidencia = Incidencias::anotar(
                $paquete,
                (string) ($data['tipo'] ?? ''),
                (string) ($data['aviso'] ?? ''),
                (string) ($data['descripcion'] ?? ''),
                (array) ($data['fotos'] ?? []),
            );
        } catch (InvalidArgumentException | RuntimeException $e) {
            Notification::make()->title('No se pudo anotar la incidencia')->body($e->getMessage())->danger()->send();

            return null;
        }

        Notification::make()
            ->title('Incidencia anotada')
            ->body($paquete->codigo . ': ' . $incidencia->tipoTexto() . '. Queda abierta hasta que un administrador anote cómo se resolvió.')
            ->success()
            ->actions(Permisos::puede(Permisos::VER_INCIDENCIAS)
                ? [AccionDeAviso::make('ver_incidencias')->label('Ver incidencias')->url(static::getUrl())]
                : [])
            ->send();

        return $incidencia;
    }

    /** "Resolver", en la fila de cada abierta: cómo se resolvió. Solo los administradores. */
    protected static function accionResolver(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('resolver')
            ->label('Resolver')
            ->icon('heroicon-m-check-circle')
            ->color('success')
            ->visible(fn (Incidencia $record): bool => $record->abierta() && Permisos::puede(Permisos::RESOLVER_INCIDENCIAS))
            ->authorize(fn (): bool => Permisos::puede(Permisos::RESOLVER_INCIDENCIAS))
            ->modalHeading(fn (Incidencia $record): string => 'Resolver: ' . $record->tipoTexto() . ' · ' . $record->codigo)
            ->modalDescription(fn (Incidencia $record): string => Str::limit($record->descripcion, 200))
            ->modalWidth(MaxWidth::Large)
            // Si se resolvió antes y se volvió a abrir, lo que se escribió esa vez ya aparece
            ->fillForm(fn (Incidencia $record): array => ['resolucion' => $record->resolucion])
            ->form([
                Forms\Components\Textarea::make('resolucion')
                    ->label('Cómo se resolvió')
                    ->placeholder('Por ejemplo: se habló con el remitente y se le devolvió el costo del envío.')
                    ->rows(4)
                    ->required()
                    ->maxLength(Incidencias::MAX_TEXTO)
                    ->validationMessages([
                        'required' => 'Escribe cómo se resolvió.',
                        'max' => 'Puede tener hasta ' . Incidencias::MAX_TEXTO . ' letras.',
                    ]),
            ])
            ->modalSubmitActionLabel('Marcar como resuelta')
            ->action(function (Incidencia $record, array $data, Pages\ListIncidencias $livewire): void {
                try {
                    $hecho = Incidencias::resolver($record, (string) ($data['resolucion'] ?? ''));
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title('No se pudo resolver')->body($e->getMessage())->warning()->send();

                    return;
                }

                if (! $hecho) {
                    Notification::make()->title('Esa incidencia ya estaba resuelta')->warning()->send();

                    return;
                }

                Notification::make()->title('Incidencia resuelta')->body($record->codigo . ': ' . $record->tipoTexto())->success()->send();

                static::recargar($livewire);
            });
    }

    /** "Volver a abrir", en los tres puntos de una resuelta: se resolvió por error, o el problema volvió. */
    protected static function accionReabrir(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('reabrir')
            ->label('Volver a abrir')
            ->icon('heroicon-m-arrow-uturn-left')
            ->color('gray')
            ->visible(fn (Incidencia $record): bool => ! $record->abierta() && Permisos::puede(Permisos::RESOLVER_INCIDENCIAS))
            ->authorize(fn (): bool => Permisos::puede(Permisos::RESOLVER_INCIDENCIAS))
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-arrow-uturn-left')
            ->modalHeading(fn (Incidencia $record): string => 'Volver a abrir: ' . $record->tipoTexto() . ' · ' . $record->codigo)
            ->modalDescription('Vuelve a la lista de abiertas y al número rojo del menú. Lo que se escribió al resolverla aparece la próxima vez que se resuelva.')
            ->modalSubmitActionLabel('Volver a abrir')
            ->action(function (Incidencia $record, Pages\ListIncidencias $livewire): void {
                if (! Incidencias::reabrir($record)) {
                    Notification::make()->title('Esa incidencia ya estaba abierta')->warning()->send();

                    return;
                }

                Notification::make()->title('Incidencia abierta otra vez')->body($record->codigo . ': ' . $record->tipoTexto())->success()->send();

                static::recargar($livewire);
            });
    }

    /**
     * Vuelve a cargar la lista, con el filtro y la búsqueda que tenía: el menú se arma al cargar la página, y así el
     * número rojo queda al día (como al guardar el QR de cobro). El aviso de arriba sale igual, después de cargar.
     */
    protected static function recargar(Pages\ListIncidencias $livewire): void
    {
        $filtros = collect($livewire->tableFilters ?? [])
            ->filter(fn (mixed $filtro): bool => is_array($filtro) && filled($filtro['value'] ?? null))
            ->all();

        $livewire->redirect(static::getUrl('index', array_filter([
            'tableFilters' => $filtros,
            'tableSearch' => $livewire->tableSearch,
        ])));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListIncidencias::route('/'),
        ];
    }
}
