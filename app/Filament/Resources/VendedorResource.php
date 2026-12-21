<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VendedorResource\Pages;
use App\Models\Bitacora;
use App\Models\Vendedor;
use App\Services\EnlaceVendedor;
use App\Services\LogoVendedor;
use App\Services\PedidosVendedor;
use App\Services\PedirRecojo;
use App\Services\PlazoCustodia;
use App\Services\Recojos;
use App\Services\ResumenDelMes;
use App\Support\AccionAvisoPlazo;
use App\Support\Permisos;
use App\Support\Telefono;
use Filament\Actions\StaticAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\MaxWidth;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/**
 * Vendedores (parte 5 del plan; lo aprobó Franz el 18 de noviembre): cada remitente, reconocido por su celular,
 * con cuántos paquetes dejó y su enlace privado (App\Services\EnlaceVendedor). El enlace se envía a mano desde el
 * WhatsApp de la oficina (gratis), con el mensaje ya escrito. Lo ven quienes registran (administradores y caja);
 * cambiar el enlace es del administrador. Los vendedores se anotan solos al registrar sus paquetes.
 *
 * Aquí también se programan sus recojos (App\Services\Recojos): el día, quién va y una nota. La ubicación del
 * vendedor no es obligatoria: se guarda una sola vez, al programar o con "Ubicación".
 */
class VendedorResource extends Resource
{
    protected static ?string $model = Vendedor::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = 'Vendedores';
    protected static ?int $navigationSort = 4;

    protected static ?string $modelLabel = 'vendedor';

    protected static ?string $pluralModelLabel = 'vendedores';

    protected static ?string $slug = 'vendedores';

    public static function canViewAny(): bool
    {
        return Permisos::puede(Permisos::REGISTRAR);
    }

    /** En rojo: a cuántos vendedores falta avisarles que sus paquetes cumplieron los 30 días. */
    public static function getNavigationBadge(): ?string
    {
        $avisos = PlazoCustodia::vendedoresPorAvisar();

        return $avisos > 0 ? (string) $avisos : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Vendedores a los que falta avisar que sus paquetes cumplieron ' . PlazoCustodia::dias() . ' días';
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

    public static function table(Table $table): Table
    {
        $desde = now()->subDays(EnlaceVendedor::DIAS)->startOfDay();
        $paquetes = fn (?int $cantidad): string => (int) $cantidad === 1 ? '1 paquete' : (int) $cantidad . ' paquetes';

        return $table
            // Lo que se cuenta de sus paquetes, en la misma consulta
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['enviadoPor:id,name', 'recojoPendiente.repartidor:id,name', 'logoPor:id,name'])
                ->withCount([
                    'paquetes as recientes' => fn (Builder $q) => $q->where('created_at', '>=', $desde),
                    'paquetes as en_oficina' => fn (Builder $q) => $q->where('estado', 'pendiente')->where('domicilio', false),
                    // Los que cumplieron los 30 días y falta avisarle (App\Services\PlazoCustodia)
                    'paquetes as por_avisar' => fn (Builder $q) => PlazoCustodia::porAvisar($q),
                    // Los pedidos que anotó en su página y todavía no trae (App\Services\PedidosVendedor)
                    'pedidos as por_traer' => fn (Builder $q) => PedidosVendedor::porTraer($q),
                    // En cuántos celulares activó los avisos de su página (App\Services\Avisos\AvisosVendedor)
                    'suscripcionesAvisos as con_avisos',
                ])
                ->withMax('paquetes as ultimo_paquete', 'created_at'))
            ->defaultSort('ultimo_paquete', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                // Su logo, chiquito (2 de diciembre: App\Services\LogoVendedor): se ve quién ya tiene. Sin logo, nada
                Tables\Columns\ImageColumn::make('logo_imagen')
                    ->label('')
                    ->state(fn (Vendedor $record): ?string => LogoVendedor::urlPanel($record))
                    ->tooltip(fn (Vendedor $record): ?string => LogoVendedor::quien($record))
                    ->circular()
                    ->size(40)
                    // En ImageColumn, width() es el ancho de la imagen, no el de la columna: el tamaño lo pone size()
                    ->extraImgAttributes(fn (Vendedor $record): array => ['alt' => 'Logo de ' . $record->nombre, 'loading' => 'lazy'])
                    ->grow(false),

                Tables\Columns\TextColumn::make('nombre')
                    ->label('Vendedor')
                    ->description(fn (Vendedor $record): string => Telefono::corto($record->telefono)
                        . ((int) $record->por_avisar > 0
                            ? ' · ' . ((int) $record->por_avisar === 1 ? '1 paquete cumplió ' : (int) $record->por_avisar . ' paquetes cumplieron ') . PlazoCustodia::dias() . ' días'
                            : ''))
                    ->weight(FontWeight::Medium)
                    ->wrap()
                    ->searchable(['nombre', 'telefono']),

                // Debajo, cuántos siguen esperando en la oficina: en una columna aparte, la tabla no entraba en una
                // computadora portátil junto con el recojo
                Tables\Columns\TextColumn::make('recientes')
                    ->label('Últimos ' . EnlaceVendedor::DIAS . ' días')
                    ->formatStateUsing(fn ($state): string => $paquetes($state))
                    ->description(fn (Vendedor $record): ?string => implode(' · ', array_filter([
                        (int) $record->en_oficina > 0 ? (int) $record->en_oficina . ' en la oficina' : null,
                        (int) $record->por_traer > 0 ? ((int) $record->por_traer === 1 ? '1 pedido anotado' : (int) $record->por_traer . ' pedidos anotados') : null,
                    ])) ?: null)
                    ->sortable()
                    ->visibleFrom('md'),

                Tables\Columns\TextColumn::make('ultimo_paquete')
                    ->label('Último paquete')
                    ->formatStateUsing(fn ($state): string => $state ? EnlaceVendedor::fecha(Carbon::parse($state)) : '—')
                    ->sortable()
                    ->visibleFrom('2xl'),

                // Su recojo pendiente: el día (atrasado, en rojo) y, debajo, quién va y si falta su ubicación.
                // También en el celular: es lo que más cambia en esta lista
                Tables\Columns\TextColumn::make('recojo')
                    ->label('Recojo')
                    ->state(fn (Vendedor $record): string => $record->recojoPendiente ? Recojos::cuando($record->recojoPendiente) : '—')
                    ->color(fn (Vendedor $record): ?string => $record->recojoPendiente?->fecha?->lt(today()) ? 'danger' : null)
                    ->description(fn (Vendedor $record): ?string => $record->recojoPendiente
                        ? implode(' · ', array_filter([
                            Recojos::quienVa($record->recojoPendiente),
                            // Si lo pidió él desde su enlace: en qué horario y cuántos son (App\Services\PedirRecojo)
                            PedirRecojo::detalle($record->recojoPendiente),
                            $record->tieneUbicacion() ? null : 'Falta su ubicación',
                        ]))
                        : null)
                    ->wrap(),

                // Si ya tiene su enlace: el personal sabe a quién falta enviárselo
                Tables\Columns\TextColumn::make('enlace_enviado_at')
                    ->label('Su enlace')
                    ->state(fn (Vendedor $record): string => EnlaceVendedor::enviado($record) ?? 'Todavía no se le envió')
                    ->color(fn (Vendedor $record): string => $record->enlace_enviado_at !== null ? 'gray' : 'warning')
                    ->icon(fn (Vendedor $record): ?string => $record->enlace_enviado_at !== null ? 'heroicon-m-check' : null)
                    // Debajo, si usa la app de su página (27 de noviembre): «Usa la app · la abrió hoy», y si activó los
                    // avisos en su celular: «· recibe avisos»
                    ->description(function (Vendedor $record): ?string {
                        $app = EnlaceVendedor::app($record);

                        if ((int) $record->con_avisos === 0) {
                            return $app;
                        }

                        return $app !== null ? $app . ' · recibe avisos' : 'Recibe avisos en su celular';
                    })
                    ->wrap()
                    ->sortable()
                    ->visibleFrom('md'),
            ])
            ->filters([
                // Los que instalaron su página en el celular o la abren desde el ícono (EnlaceVendedor::app)
                Tables\Filters\Filter::make('usa_app')
                    ->label('Usan la app')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where(fn (Builder $q) => $q
                        ->whereNotNull('app_abierta_at')
                        ->orWhereNotNull('app_instalada_at'))),
                // Los que activaron los avisos de su página en su celular (App\Services\Avisos\AvisosVendedor)
                Tables\Filters\Filter::make('con_avisos')
                    ->label('Reciben avisos')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereHas('suscripcionesAvisos')),
            ])
            // En el celular, los dos botones de la fila van solo con su ícono (eb-accion-corta, en css/app-movil.css):
            // con su texto, la fila no entraba en la pantalla
            ->actions([
                // Sus paquetes cumplieron los 30 días: el mismo aviso que en Paquetes, con todos juntos
                AccionAvisoPlazo::paraVendedor()
                    ->icon('heroicon-m-bell-alert')
                    ->color('danger')
                    ->extraAttributes(['class' => 'eb-accion-corta']),

                static::accionRecojo()->extraAttributes(['class' => 'eb-accion-corta']),

                // A la vista mientras no se le envió; después, "Enviar otra vez" va en los tres puntos
                static::accionEnviarEnlace('enviar_enlace')
                    ->extraAttributes(['class' => 'eb-accion-corta'])
                    ->visible(fn (Vendedor $record): bool => $record->enlace_enviado_at === null),

                Tables\Actions\ActionGroup::make([
                    static::accionEnviarEnlace('enviar_otra_vez')
                        ->visible(fn (Vendedor $record): bool => $record->enlace_enviado_at !== null),

                    static::accionResumen(),

                    // Lo mismo que ve el vendedor. Con la sesión del panel abierta no va al registro de accesos
                    Tables\Actions\Action::make('ver_pagina')
                        ->label('Ver su página')
                        ->icon('heroicon-m-arrow-top-right-on-square')
                        ->url(fn (Vendedor $record): string => $record->url(), shouldOpenInNewTab: true),

                    static::accionLogo(),

                    Tables\Actions\Action::make('quitar_logo')
                        ->label('Quitar logo')
                        ->icon('heroicon-m-photo')
                        ->color('danger')
                        ->visible(fn (Vendedor $record): bool => LogoVendedor::tiene($record))
                        ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
                        ->requiresConfirmation()
                        ->modalHeading(fn (Vendedor $record): string => 'Quitar el logo de ' . $record->nombre)
                        ->modalDescription('Su página y el ícono de su app vuelven al cubo de Encarbox.')
                        ->modalSubmitActionLabel('Quitar logo')
                        ->modalCancelActionLabel('Volver')
                        ->action(function (Vendedor $record): void {
                            LogoVendedor::quitar($record)
                                ? Notification::make()->title('Logo quitado')->success()->send()
                                : Notification::make()->title('Ya no tenía logo')->warning()->send();
                        }),

                    // La imagen «Compra segura con Encarbox» con su nombre y su logo, para los estados de WhatsApp
                    Tables\Actions\Action::make('compra_segura')
                        ->label('Imagen para estados')
                        ->icon('heroicon-m-arrow-down-tray')
                        ->url(fn (Vendedor $record): string => route('filament.admin.vendedores.compra-segura', ['vendedor' => $record->getKey()])),

                    // Dónde recogerle: se guarda una sola vez, para todos sus recojos
                    Tables\Actions\Action::make('ubicacion')
                        ->label('Ubicación')
                        ->icon('heroicon-m-map-pin')
                        ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
                        ->modalHeading(fn (Vendedor $record): string => 'Dónde recoger a ' . $record->nombre)
                        ->modalDescription(fn (Vendedor $record): string => $record->tieneUbicacion()
                            ? 'Ya tiene una ubicación guardada: la nueva la reemplaza. También se puede marcar en el Mapa de domicilios, con su recojo del día.'
                            : 'Todavía no tiene ubicación. También se puede marcar en el Mapa de domicilios, con su recojo del día.')
                        ->fillForm(fn (Vendedor $record): array => ['direccion' => $record->direccion])
                        ->form([
                            // Aquí es lo que se viene a hacer: sin "(opcional)"
                            static::campoUbicacion()
                                ->label('Ubicación')
                                ->helperText('Si la mandó por WhatsApp: tócala, se abre Google Maps, y copia la dirección de esa página. O en Google Maps, con el botón derecho en el lugar, copia los dos números de arriba.')
                                ->required()
                                ->validationMessages(['required' => 'Pega el enlace de Google Maps o las coordenadas.']),
                            static::campoDireccion(),
                        ])
                        ->modalSubmitActionLabel('Guardar ubicación')
                        ->action(function (Vendedor $record, array $data): void {
                            Recojos::guardarUbicacion($record, Recojos::ubicacionDe($data['ubicacion'] ?? null), $data['direccion'] ?? null);

                            Notification::make()->title('Ubicación guardada')->success()->send();
                        }),

                    Tables\Actions\Action::make('confirmar_recojo')
                        ->label('Confirmarle el recojo por WhatsApp')
                        ->icon('heroicon-m-chat-bubble-left-right')
                        ->visible(fn (Vendedor $record): bool => $record->recojoPendiente?->repartidor_id !== null
                            && PedirRecojo::enlaceConfirmacion($record->recojoPendiente->setRelation('vendedor', $record)) !== null)
                        ->url(fn (Vendedor $record): ?string => $record->recojoPendiente
                            ? PedirRecojo::enlaceConfirmacion($record->recojoPendiente->setRelation('vendedor', $record))
                            : null, shouldOpenInNewTab: true),

                    Tables\Actions\Action::make('cancelar_recojo')
                        ->label('Cancelar recojo')
                        ->icon('heroicon-m-x-mark')
                        ->color('danger')
                        ->visible(fn (Vendedor $record): bool => $record->recojoPendiente !== null)
                        ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
                        ->requiresConfirmation()
                        ->modalHeading(fn (Vendedor $record): string => 'Cancelar el recojo de ' . $record->nombre)
                        ->modalDescription(fn (Vendedor $record): string => ($record->recojoPendiente ? Recojos::texto($record->recojoPendiente) . '. ' : '')
                            . 'Sale de Mi ruta y del Mapa de domicilios.')
                        ->modalSubmitActionLabel('Cancelar recojo')
                        ->modalCancelActionLabel('Volver')
                        ->action(function (Vendedor $record): void {
                            $recojo = Recojos::pendiente($record);

                            if ($recojo === null || ! Recojos::cancelar($recojo)) {
                                Notification::make()->title('Ese recojo ya no estaba pendiente')->warning()->send();

                                return;
                            }

                            Notification::make()->title('Recojo cancelado')->success()->send();
                        }),

                    // Si el enlace llegó a quien no debía: el de ahora deja de funcionar
                    Tables\Actions\Action::make('cambiar_enlace')
                        ->label('Cambiar enlace')
                        ->icon('heroicon-m-arrow-path')
                        ->color('danger')
                        ->visible(fn (): bool => Permisos::esAdmin())
                        ->authorize(fn (): bool => Permisos::esAdmin())
                        ->requiresConfirmation()
                        ->modalHeading(fn (Vendedor $record): string => 'Cambiar el enlace de ' . $record->nombre)
                        ->modalDescription('El enlace de ahora deja de funcionar, también el QR de los comprobantes que ya se imprimieron. Después envíale el nuevo con «Enviar enlace».')
                        ->modalSubmitActionLabel('Cambiar enlace')
                        ->action(function (Vendedor $record): void {
                            $record->cambiarEnlace();

                            Bitacora::anotar('vendedores', 'Cambió el enlace de ' . $record->nombre, $record, [
                                Bitacora::dato('Celular', Telefono::corto($record->telefono)),
                            ]);

                            Notification::make()
                                ->title('Enlace cambiado')
                                ->body('El de antes ya no funciona. Envíale el nuevo con «Enviar enlace».')
                                ->success()
                                ->send();
                        }),
                ])
                    ->label('Más acciones')
                    ->tooltip('Más acciones')
                    ->color('gray'),
            ])
            ->recordUrl(null)
            ->searchPlaceholder('Nombre o celular…')
            ->emptyStateHeading('Todavía no hay vendedores')
            ->emptyStateDescription('Se anotan solos al registrar sus paquetes, o con «Nuevo vendedor».')
            ->emptyStateIcon('heroicon-o-building-storefront');
    }

    /**
     * «Poner logo» o «Cambiar logo» (2 de diciembre, App\Services\LogoVendedor): el que mandó por WhatsApp. Se arman
     * solos los íconos de su app y de su página; el vendedor también lo puede poner desde su página.
     */
    protected static function accionLogo(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('logo')
            ->label(fn (Vendedor $record): string => LogoVendedor::tiene($record) ? 'Cambiar logo' : 'Poner logo')
            ->icon('heroicon-m-photo')
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            ->modalHeading(fn (Vendedor $record): string => 'El logo de ' . $record->nombre)
            ->modalDescription(fn (Vendedor $record): string => 'Va en el ícono de la app de su página, arriba en su página y en esta lista. '
                . 'Mejor cuadrado, con fondo blanco o transparente: el sistema le recorta el borde vacío y lo centra. '
                . (LogoVendedor::tiene($record) ? (LogoVendedor::quien($record) . '. ') : '')
                . 'Si ya tiene la app instalada, el ícono puede tardar un día en cambiar en su celular.')
            ->modalWidth(MaxWidth::Large)
            ->form([
                Forms\Components\FileUpload::make('logo')
                    ->label('Imagen del logo')
                    ->helperText('PNG, JPG o WEBP, de hasta ' . LogoVendedor::MAX_MB . ' MB. Con «Editar» (el lápiz) lo puedes recortar.')
                    ->required()
                    ->image()
                    ->imageEditor()
                    ->imageEditorAspectRatios([null, '1:1'])
                    ->storeFiles(false)
                    // Esta revisión va primero para que el aviso salga en claro y en español
                    ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                        if ($value instanceof \Illuminate\Http\UploadedFile && ($problema = LogoVendedor::problema($value))) {
                            $fail($problema);
                        }
                    })
                    ->acceptedFileTypes(array_keys(LogoVendedor::TIPOS))
                    ->maxSize(LogoVendedor::MAX_MB * 1024)
                    ->validationMessages(['required' => 'Elige la imagen del logo.']),
            ])
            ->modalSubmitActionLabel('Guardar logo')
            ->action(function (Vendedor $record, array $data, Tables\Actions\Action $action): void {
                try {
                    LogoVendedor::guardar($record, $data['logo']);
                } catch (\InvalidArgumentException | \RuntimeException $e) {
                    Notification::make()->title('No se pudo guardar el logo')->body($e->getMessage())->danger()->send();
                    $action->halt();
                }

                Notification::make()
                    ->title('Logo guardado')
                    ->body('Ya va en su página y en el ícono de su app.')
                    ->success()
                    ->send();
            });
    }

    /**
     * "Programar recojo" (o "Cambiar recojo", si ya tiene uno pendiente): el día, quién va y una nota. Si todavía no
     * tiene ubicación, se puede pegar aquí, pero no es obligatoria (lo pidió Franz): se coordina por WhatsApp.
     */
    protected static function accionRecojo(): Tables\Actions\Action
    {
        // Lo pidió el vendedor desde su enlace y todavía nadie va (App\Services\PedirRecojo): falta elegir quién
        $sinNadie = fn (Vendedor $record): bool => $record->recojoPendiente !== null && $record->recojoPendiente->repartidor_id === null;

        return Tables\Actions\Action::make('programar_recojo')
            ->label(fn (Vendedor $record): string => match (true) {
                $sinNadie($record) => 'Elegir quién va',
                $record->recojoPendiente !== null => 'Cambiar recojo',
                default => 'Programar recojo',
            })
            ->icon('heroicon-m-truck')
            ->color(fn (Vendedor $record): string => match (true) {
                $sinNadie($record) => 'warning',
                $record->recojoPendiente !== null => 'gray',
                default => 'primary',
            })
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            ->modalHeading(fn (Vendedor $record): string => match (true) {
                $sinNadie($record) => 'Elegir quién recoge a ' . $record->nombre,
                $record->recojoPendiente !== null => 'Cambiar el recojo de ' . $record->nombre,
                default => 'Programar un recojo para ' . $record->nombre,
            })
            ->modalDescription(fn (Vendedor $record): string => $record->recojoPendiente?->pedido_at !== null
                ? 'Lo pidió desde su enlace: ' . PedirRecojo::dia($record->recojoPendiente)
                    . (($franja = PedirRecojo::franja($record->recojoPendiente->franja)) ? ', ' . $franja : '')
                    . ', ' . PedirRecojo::cuantos($record->recojoPendiente->paquetes) . '. Sale como parada en Mi ruta de quien va. Después confírmaselo por WhatsApp.'
                : 'Sale como parada en Mi ruta de quien va, en la misma ruta que las entregas.')
            ->modalWidth(MaxWidth::Large)
            ->fillForm(fn (Vendedor $record): array => [
                'fecha' => $record->recojoPendiente?->fecha?->toDateString() ?? today()->toDateString(),
                'repartidor_id' => $record->recojoPendiente?->repartidor_id,
                'nota' => $record->recojoPendiente?->nota,
                'direccion' => $record->direccion,
            ])
            ->form(fn (Vendedor $record): array => array_values(array_filter([
                Forms\Components\DatePicker::make('fecha')
                    ->label('Día')
                    ->minDate(today())
                    ->required()
                    ->validationMessages([
                        'required' => 'Elige el día.',
                        'after_or_equal' => 'Elige hoy o un día que viene.',
                    ]),
                Forms\Components\Select::make('repartidor_id')
                    ->label('Quién va')
                    ->options(fn (): array => Permisos::repartidores()->pluck('name', 'id')->all())
                    ->required()
                    ->validationMessages(['required' => 'Elige quién va a recogerlo.']),
                Forms\Components\TextInput::make('nota')
                    ->label('Nota para quien va (opcional)')
                    ->placeholder('Por ejemplo: 3 cajas, preguntar por Juan')
                    ->maxLength(200)
                    ->validationMessages(['max' => 'La nota puede tener hasta 200 letras.']),
                // Sin ubicación guardada: se puede pegar ahora, o marcar después
                ! $record->tieneUbicacion() ? static::campoUbicacion() : null,
                ! $record->tieneUbicacion() ? static::campoDireccion() : null,
            ])))
            ->modalSubmitActionLabel(fn (Vendedor $record): string => match (true) {
                $sinNadie($record) => 'Guardar',
                $record->recojoPendiente !== null => 'Guardar cambios',
                default => 'Programar recojo',
            })
            ->action(function (Vendedor $record, array $data): void {
                $repartidor = Permisos::repartidores()->find((int) ($data['repartidor_id'] ?? 0));

                if ($repartidor === null) {
                    Notification::make()->title('Elige quién va a recogerlo')->danger()->send();

                    return;
                }

                Recojos::guardarUbicacion($record, Recojos::ubicacionDe($data['ubicacion'] ?? null), $data['direccion'] ?? null);
                // Elegir quién va en uno que pidió el vendedor también es programarlo
                $nuevo = Recojos::pendiente($record)?->repartidor_id === null;
                $recojo = Recojos::programar($record, (string) $data['fecha'], (int) $repartidor->getKey(), $data['nota'] ?? null, auth()->user());
                $confirmar = PedirRecojo::enlaceConfirmacion($recojo->load('vendedor'));

                Notification::make()
                    ->title($nuevo ? 'Recojo programado' : 'Recojo cambiado')
                    ->body(Recojos::texto($recojo->load('repartidor:id,name')) . '.'
                        . ($record->fresh()->tieneUbicacion() ? '' : ' Falta su ubicación: márcala en el Mapa de domicilios o en «Ubicación».'))
                    ->success()
                    // Para confirmárselo desde el WhatsApp de la oficina (gratis), con el mensaje ya escrito
                    ->actions($confirmar !== null ? [
                        \Filament\Notifications\Actions\Action::make('confirmar')
                            ->label('Confirmarle por WhatsApp')
                            ->button()
                            ->color('success')
                            ->url($confirmar, shouldOpenInNewTab: true),
                    ] : [])
                    ->duration(20000)
                    ->send();
            });
    }

    /** Donde se pega la ubicación: el enlace de Google Maps (el que abre WhatsApp Web al tocar una ubicación) o las coordenadas. */
    protected static function campoUbicacion(): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make('ubicacion')
            ->label('Ubicación (opcional)')
            ->placeholder('Enlace de Google Maps o coordenadas')
            ->helperText('Si la mandó por WhatsApp: tócala, se abre Google Maps, y copia la dirección de esa página. Si no, se coordina por WhatsApp y se marca después.')
            ->maxLength(2000)
            ->rule(fn (): \Closure => function (string $atributo, mixed $valor, \Closure $falla): void {
                if (filled($valor) && Recojos::ubicacionDe((string) $valor) === null) {
                    $falla('Ese enlace no trae la ubicación (o queda fuera de Cochabamba). Ábrela en Google Maps y copia la dirección completa de la página, o márcala después en el Mapa de domicilios.');
                }
            })
            ->validationMessages(['max' => 'Ese texto es demasiado largo para ser una ubicación.']);
    }

    protected static function campoDireccion(): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make('direccion')
            ->label('Dirección o referencia (opcional)')
            ->placeholder('Por ejemplo: Av. América casi Pando, tienda verde')
            ->maxLength(255)
            ->validationMessages(['max' => 'La dirección puede tener hasta 255 letras.']);
    }

    /**
     * "Enviar enlace": una ventana con el mensaje tal cual le llega, "Enviar por WhatsApp" (abre el WhatsApp de la
     * oficina con el mensaje ya escrito: gratis, porque no es una plantilla) y "Ya se lo envié", que anota quién y
     * cuándo. Como "Escribirle" en Paquetes. A la vista hasta que se le envía; después, "Enviar otra vez", en los
     * tres puntos.
     */
    protected static function accionEnviarEnlace(string $nombre): Tables\Actions\Action
    {
        return Tables\Actions\Action::make($nombre)
            ->label($nombre === 'enviar_otra_vez' ? 'Enviar otra vez' : 'Enviar enlace')
            ->icon('heroicon-m-chat-bubble-left-right')
            ->color($nombre === 'enviar_otra_vez' ? 'gray' : 'success')
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            ->modalHeading('Enviarle su enlace')
            ->modalDescription(fn (Vendedor $record): string => 'Para ' . $record->nombre . ', al ' . Telefono::corto($record->telefono) . '.')
            ->modalContent(fn (Vendedor $record) => view('filament.vendedores.enviar-enlace', [
                'mensaje' => EnlaceVendedor::mensaje($record),
                'enviado' => EnlaceVendedor::enviado($record, conHora: true),
                'sinWhatsapp' => EnlaceVendedor::enlaceWhatsapp($record) === null,
            ]))
            ->modalWidth(MaxWidth::ExtraLarge)
            ->modalSubmitActionLabel('Ya se lo envié')
            ->modalSubmitAction(fn (StaticAction $action): StaticAction => $action->color('primary'))
            // Primero WhatsApp y después "Ya se lo envié", en el orden en que se usan
            ->modalFooterActions(fn (Tables\Actions\Action $action, Vendedor $record): array => array_values(array_filter([
                ($enlace = EnlaceVendedor::enlaceWhatsapp($record)) !== null
                    ? $action->makeModalAction('whatsapp')
                        ->label('Enviar por WhatsApp')
                        ->icon('heroicon-m-chat-bubble-left-right')
                        ->color('success')
                        ->url($enlace, shouldOpenInNewTab: true)
                    : null,
                $action->getModalSubmitAction(),
                $action->getModalCancelAction(),
            ])))
            ->action(function (Vendedor $record): void {
                EnlaceVendedor::anotarEnvio($record, auth()->user());

                Notification::make()
                    ->title('Anotado: le enviaste su enlace a ' . $record->nombre)
                    ->success()
                    ->send();
            });
    }

    /**
     * «Resumen del mes» (lo eligió Franz el 20 de noviembre: cuando quiera el personal, sin recordatorios): se elige
     * el mes, se ve el mensaje tal cual le llega (App\Services\ResumenDelMes), «Enviar por WhatsApp» lo abre en el
     * WhatsApp de la oficina con el mensaje ya escrito (gratis) y «Ya se lo envié» anota quién y cuándo, por mes.
     * El botón de WhatsApp va dentro de la ventana y no abajo: así cambia con el mes elegido.
     */
    protected static function accionResumen(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('resumen')
            ->label('Resumen del mes')
            ->icon('heroicon-m-chart-bar')
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            ->modalHeading(fn (Vendedor $record): string => 'Resumen del mes de ' . $record->nombre)
            ->modalDescription(fn (Vendedor $record): string => 'Para enviarle al ' . Telefono::corto($record->telefono)
                . ': los paquetes que nos dejó ese mes y cómo van ahora.')
            ->fillForm(fn (Vendedor $record): array => ['mes' => ResumenDelMes::sugerido(ResumenDelMes::meses($record))])
            ->form([
                Forms\Components\Select::make('mes')
                    ->label('Mes')
                    ->options(fn (Vendedor $record): array => ResumenDelMes::meses($record))
                    ->selectablePlaceholder(false)
                    ->live()
                    ->required()
                    ->in(fn (Vendedor $record): array => array_keys(ResumenDelMes::meses($record)))
                    ->validationMessages([
                        'required' => 'Elige el mes.',
                        'in' => 'Elige uno de los meses de la lista.',
                    ])
                    ->visible(fn (Vendedor $record): bool => ResumenDelMes::meses($record) !== []),

                Forms\Components\Placeholder::make('vista')
                    ->hiddenLabel()
                    ->content(fn (Forms\Get $get, Vendedor $record): HtmlString => static::vistaResumen($record, $get('mes'))),
            ])
            ->modalWidth(MaxWidth::ExtraLarge)
            // Sin meses con paquetes no hay nada que anotar
            ->modalSubmitAction(fn (StaticAction $action, Vendedor $record): StaticAction|false => ResumenDelMes::meses($record) === []
                ? false
                : $action->label('Ya se lo envié')->color('primary'))
            ->action(function (Vendedor $record, array $data): void {
                $mes = ResumenDelMes::desde($data['mes'] ?? null);

                if ($mes === null || ResumenDelMes::de($record, $mes)['dejados'] === 0) {
                    Notification::make()->title('Ese mes no nos dejó paquetes: no hay resumen que anotar')->warning()->send();

                    return;
                }

                ResumenDelMes::anotarEnvio($record, $mes, auth()->user());

                Notification::make()
                    ->title('Anotado: le enviaste a ' . $record->nombre . ' su resumen de ' . ResumenDelMes::nombreMes($mes))
                    ->success()
                    ->send();
            });
    }

    /** Lo de adentro de «Resumen del mes», para el mes elegido: si ya se envió, el mensaje y el botón de WhatsApp. */
    protected static function vistaResumen(Vendedor $vendedor, ?string $mes): HtmlString
    {
        $inicio = ResumenDelMes::desde($mes);
        $mensaje = $inicio !== null ? ResumenDelMes::mensaje($vendedor, ResumenDelMes::de($vendedor, $inicio)) : null;

        return new HtmlString(view('filament.vendedores.resumen', [
            'mensaje' => $mensaje,
            'mes' => $inicio !== null ? ResumenDelMes::nombreMes($inicio) : null,
            'enviado' => $inicio !== null ? ResumenDelMes::enviado($vendedor, $inicio) : null,
            'whatsapp' => ResumenDelMes::enlaceWhatsapp($vendedor, $mensaje),
            'sinWhatsapp' => Telefono::paraWhatsapp($vendedor->telefono) === null,
        ])->render());
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVendedores::route('/'),
        ];
    }
}
