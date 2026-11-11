<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PackageResource\Pages;
use App\Models\Package;
use App\Models\Movimiento;
use App\Services\TicketTermico;
use App\Support\Telefono;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontFamily;
use Filament\Tables;
use Filament\Tables\Table;

class PackageResource extends Resource
{
    protected static ?string $model = Package::class;
    protected static ?string $modelLabel = 'Paquete';
    protected static ?string $pluralModelLabel = 'Paquetes';
    protected static ?string $navigationLabel = 'Paquetes';
    protected static ?string $navigationIcon = 'heroicon-o-rectangle-stack';

    public const ESTADOS_RECEPCION = [
        'buen_estado' => 'Buen estado',
        'golpeado' => 'Caja golpeada',
        'abierto' => 'Abierto',
        'mojado' => 'Mojado',
    ];

    public const METODOS_PAGO = [
        'efectivo' => 'Efectivo',
        'qr' => 'QR',
    ];

    /**
     * Campos de UN paquete. Se usan en la lista de "crear" y en el formulario de "editar".
     */
    protected static function camposPaquete(): array
    {
        return [
            Forms\Components\TextInput::make('destinatario_nombre')
                ->label('Destinatario')
                ->required()
                ->live(onBlur: true),

            Forms\Components\TextInput::make('destinatario_telefono')
                ->label('Celular del destinatario')
                ->tel()
                ->required()
                ->rule(Telefono::regla())
                ->helperText('Bolivia: 8 dígitos (71234567). Otro país: +código y número'),

            Forms\Components\TextInput::make('descripcion')
                ->label('Descripción')
                ->required()
                ->maxLength(120)
                ->helperText('Varios bultos: sepáralos con ; (ej.: camisa; libro) y cada talón mostrará el suyo')
                ->columnSpanFull(),

            Forms\Components\TextInput::make('bultos')
                ->label('Bultos')
                ->numeric()
                ->minValue(1)
                ->default(1)
                ->required(),

            Forms\Components\TextInput::make('ubicacion')
                ->label('Casillero')
                ->placeholder('Ej: B-12')
                ->required(),

            Forms\Components\TextInput::make('costo_almacenaje')
                ->label('Tarifa de almacenaje')
                ->numeric()
                ->minValue(0)
                ->prefix('Bs.')
                ->default(fn() => config('encarbox.costo_por_defecto'))
                ->disabled(fn(string $operation, ?\Illuminate\Database\Eloquent\Model $record) => $operation === 'edit' && $record?->estado === 'entregado')
                ->helperText('Por cada ' . config('encarbox.periodo_dias') . ' días. Normalmente Bs 3; cámbiala según el tamaño. La paga el destinatario al retirar.')
                ->required(),

            Forms\Components\ToggleButtons::make('estado_recepcion')
                ->label('Estado al recibir')
                ->options(self::ESTADOS_RECEPCION)
                ->colors([
                    'buen_estado' => 'success',
                    'golpeado' => 'warning',
                    'abierto' => 'danger',
                    'mojado' => 'danger',
                ])
                ->default('buen_estado')
                ->inline()
                ->required(),

            Forms\Components\Toggle::make('fragil')
                ->label('Frágil'),

            Forms\Components\Toggle::make('contiene_valores')
                ->label('Contiene valores (dinero, joyas, documentos)')
                ->helperText('Solo en sobre o caja cerrada. El valor declarado es la responsabilidad máxima.')
                ->live(),

            Forms\Components\TextInput::make('valor_declarado')
                ->label('Valor declarado')
                ->numeric()
                ->prefix('Bs.')
                ->required(fn(Get $get) => (bool) $get('contiene_valores'))
                ->minValue(fn(Get $get) => $get('contiene_valores') ? 1 : 0)
                ->helperText(fn(Get $get) => $get('contiene_valores')
                    ? 'Obligatorio cuando el paquete contiene valores.'
                    : 'Opcional. Sin valor declarado, la responsabilidad máxima es Bs 100.'),

            Forms\Components\Toggle::make('domicilio')
                ->label('Entrega a domicilio')
                ->live(),

            Forms\Components\Textarea::make('domicilio_direccion')
                ->label('Dirección y referencia')
                ->rows(2)
                ->required(fn(Get $get) => (bool) $get('domicilio'))
                ->visible(fn(Get $get) => (bool) $get('domicilio'))
                ->columnSpanFull(),

            Forms\Components\TextInput::make('domicilio_monto')
                ->label('Monto del domicilio')
                ->numeric()
                ->minValue(0)
                ->prefix('Bs.')
                ->helperText('Monto acordado. Se cobra por QR antes de la entrega, desde el Mapa de domicilios.')
                ->visible(fn(Get $get) => (bool) $get('domicilio')),

            Forms\Components\Section::make('Más datos (opcional)')
                ->collapsed()
                ->schema([
                    Forms\Components\TextInput::make('destinatario_ci')
                        ->label('Carnet del destinatario'),
                    Forms\Components\Textarea::make('observaciones')
                        ->label('Observaciones')
                        ->rows(2)
                        ->columnSpanFull(),
                ])
                ->columns(2)
                ->columnSpanFull(),
        ];
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Remitente')
                    ->icon('heroicon-o-user-circle')
                    ->schema([
                        Forms\Components\TextInput::make('remitente_nombre')
                            ->label('Nombre')
                            ->required(),
                        Forms\Components\TextInput::make('remitente_telefono')
                            ->label('Celular')
                            ->tel()
                            ->required()
                            ->rule(Telefono::regla())
                            ->helperText('Bolivia: 8 dígitos (71234567). Otro país: +código y número'),
                        Forms\Components\Checkbox::make('remitente_confirmo_whatsapp')
                            ->label('El remitente ya nos escribió por WhatsApp (últimas 24h)')
                            ->helperText('Márcalo solo si el remitente te contactó primero por WhatsApp')
                            ->default(false)
                            ->visible(fn() => config('encarbox.whatsapp_enabled')),
                    ])
                    ->columns(2),

                // CREAR: uno o varios paquetes en un mismo recibo
                Forms\Components\Section::make('Paquetes')
                    ->icon('heroicon-o-cube')
                    ->visibleOn('create')
                    ->schema([
                        Forms\Components\Repeater::make('paquetes')
                            ->hiddenLabel()
                            ->schema(self::camposPaquete())
                            ->columns(2)
                            ->defaultItems(1)
                            ->minItems(1)
                            ->addActionLabel('+ Agregar otro paquete')
                            ->itemLabel(fn(array $state): ?string => $state['destinatario_nombre'] ?? null)
                            ->collapsible(),
                    ]),

                // EDITAR: un solo paquete
                Forms\Components\Section::make('Paquete')
                    ->icon('heroicon-o-cube')
                    ->visibleOn('edit')
                    ->schema([
                        Forms\Components\TextInput::make('codigo')
                            ->label('Código')
                            ->disabled()
                            ->extraInputAttributes(['class' => 'eb-mono']),
                        Forms\Components\Select::make('estado')
                            ->options([
                                'pendiente' => 'Pendiente',
                                'entregado' => 'Entregado',
                                'abandonado' => 'Abandonado',
                            ])
                            ->required(),
                        ...self::camposPaquete(),
                    ])
                    ->columns(2),


            ]);
    }

    public static function infolist(\Filament\Infolists\Infolist $infolist): \Filament\Infolists\Infolist
    {
        return $infolist->schema([
            \Filament\Infolists\Components\Section::make('Datos del paquete')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('codigo')->label('Código'),
                    \Filament\Infolists\Components\TextEntry::make('lote')->label('Recibo')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('estado')->badge(),
                    \Filament\Infolists\Components\TextEntry::make('descripcion')->label('Descripción'),
                    \Filament\Infolists\Components\TextEntry::make('bultos')->label('Bultos'),
                    \Filament\Infolists\Components\TextEntry::make('ubicacion')->label('Casillero'),
                    \Filament\Infolists\Components\TextEntry::make('estado_recepcion')
                        ->label('Estado al recibir')
                        ->formatStateUsing(fn($state) => self::ESTADOS_RECEPCION[$state] ?? $state),
                    \Filament\Infolists\Components\TextEntry::make('fragil')
                        ->label('Frágil')
                        ->badge()
                        ->formatStateUsing(fn($state) => $state ? 'Sí' : 'No'),
                    \Filament\Infolists\Components\TextEntry::make('domicilio')
                        ->label('Entrega a domicilio')
                        ->badge()
                        ->formatStateUsing(fn($state) => $state ? 'Sí' : 'No'),
                    \Filament\Infolists\Components\TextEntry::make('domicilio_monto')
                        ->label('Monto del domicilio')
                        ->money('BOB')
                        ->placeholder('—')
                        ->visible(fn($record) => (bool) $record->domicilio),
                    \Filament\Infolists\Components\TextEntry::make('domicilio_direccion')
                        ->label('Dirección de entrega')
                        ->placeholder('—')
                        ->columnSpanFull()
                        ->visible(fn($record) => (bool) $record->domicilio),
                    \Filament\Infolists\Components\TextEntry::make('costo_almacenaje')->label('Tarifa de almacenaje')->money('BOB'),
                    \Filament\Infolists\Components\IconEntry::make('contiene_valores')->label('Contiene valores')->boolean(),
                    \Filament\Infolists\Components\TextEntry::make('valor_declarado')->label('Valor declarado')->money('BOB')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('observaciones')->label('Observaciones')->placeholder('—'),
                ])->columns(2),

            \Filament\Infolists\Components\Section::make('Remitente')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('remitente_nombre')->label('Nombre'),
                    \Filament\Infolists\Components\TextEntry::make('remitente_telefono')->label('Celular'),
                    \Filament\Infolists\Components\TextEntry::make('remitente_confirmo_whatsapp')
                        ->label('Confirmó WhatsApp')
                        ->badge()
                        ->formatStateUsing(fn($state) => $state ? 'Sí' : 'No')
                        ->visible(fn() => config('encarbox.whatsapp_enabled')),
                ])->columns(3),

            \Filament\Infolists\Components\Section::make('Destinatario')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('destinatario_nombre')->label('Nombre'),
                    \Filament\Infolists\Components\TextEntry::make('destinatario_telefono')->label('Celular'),
                    \Filament\Infolists\Components\TextEntry::make('destinatario_ci')->label('Carnet')->placeholder('—'),
                ])->columns(3),

            \Filament\Infolists\Components\Section::make('Registro y entrega')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('created_at')->label('Registrado el')->dateTime('d/m/Y H:i'),
                    \Filament\Infolists\Components\TextEntry::make('registradoPor.name')->label('Registrado por'),
                    \Filament\Infolists\Components\TextEntry::make('fecha_entrega')->label('Entregado el')->dateTime('d/m/Y H:i')->placeholder('Aún no entregado'),
                    \Filament\Infolists\Components\TextEntry::make('entregadoPor.name')->label('Entregado por')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('retirado_por')->label('Retiró')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('retirado_por_ci')->label('Carnet de quien retiró')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('dias_almacenaje')->label('Días de almacenaje')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('recargo_calculado')->label('Almacenaje calculado')->money('BOB')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('recargo_cobrado')->label('Almacenaje cobrado')->money('BOB')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('recargo_motivo')->label('Motivo del cambio de monto')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('domicilio_repartidor')->label('Quién lo llevó (domicilio)')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('metodo_pago_entrega')
                        ->label('Cobro en la entrega con')
                        ->formatStateUsing(fn($state) => self::METODOS_PAGO[$state] ?? $state)
                        ->placeholder('—'),
                ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('codigo')
                    ->searchable()
                    ->fontFamily(FontFamily::Mono)
                    ->badge()
                    ->color('gray')
                    ->extraAttributes(['class' => 'eb-code-badge'])
                    ->copyable(),

                Tables\Columns\TextColumn::make('lote')
                    ->label('Recibo')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('destinatario_nombre')
                    ->label('Destinatario')
                    ->searchable(),

                Tables\Columns\TextColumn::make('destinatario_telefono')
                    ->label('Celular')
                    ->searchable(),

                Tables\Columns\TextColumn::make('ubicacion')
                    ->label('Casillero')
                    ->searchable(),

                Tables\Columns\IconColumn::make('domicilio')
                    ->label('Domicilio')
                    ->boolean()
                    ->trueIcon('heroicon-o-home')
                    ->falseIcon('heroicon-o-minus')
                    ->trueColor('warning')
                    ->falseColor('gray')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('descripcion')
                    ->limit(30),

                Tables\Columns\TextColumn::make('costo_almacenaje')
                    ->label('Tarifa')
                    ->fontFamily(FontFamily::Mono)
                    ->money('BOB'),

                Tables\Columns\BadgeColumn::make('estado')
                    ->colors([
                        'warning' => 'pendiente',
                        'success' => 'entregado',
                        'danger' => 'abandonado',
                    ]),

                Tables\Columns\TextColumn::make('dias_custodia')
                    ->label('Días')
                    ->state(fn($record) => $record->estado === 'pendiente' ? $record->diasAlmacenaje() : null)
                    ->placeholder('—')
                    ->badge()
                    ->color(fn($state) => $state > (int) config('encarbox.sitio.plazo_custodia_dias', 30)
                        ? 'danger'
                        : ($state > 7 ? 'warning' : 'gray')),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Registrado')
                    ->fontFamily(FontFamily::Mono)
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),

                Tables\Columns\TextColumn::make('fecha_entrega')
                    ->label('Entregado el')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('entregadoPor.name')
                    ->label('Entregado por')
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('estado')
                    ->options([
                        'pendiente' => 'Pendiente',
                        'entregado' => 'Entregado',
                        'abandonado' => 'Abandonado',
                    ]),
                Tables\Filters\Filter::make('vencidos')
                    ->label('Más de 30 días sin retirar')
                    ->toggle()
                    ->query(fn($query) => $query
                        ->where('estado', 'pendiente')
                        ->where('created_at', '<', now()->subDays((int) config('encarbox.sitio.plazo_custodia_dias', 30))->startOfDay())),

                Tables\Filters\TernaryFilter::make('domicilio')
                    ->label('Domicilio')
                    ->placeholder('Todos')
                    ->trueLabel('Solo a domicilio')
                    ->falseLabel('Solo en oficina'),

                Tables\Filters\Filter::make('rango_fechas')
                    ->label('Rango de fechas')
                    ->form([
                        Forms\Components\DatePicker::make('desde')
                            ->label('Desde'),
                        Forms\Components\DatePicker::make('hasta')
                            ->label('Hasta'),
                    ])
                    ->query(fn($query, array $data) => $query->entreFechas(
                        $data['desde'] ?? null,
                        $data['hasta'] ?? null,
                    ))
                    ->indicateUsing(function (array $data): array {
                        $indicadores = [];

                        if ($data['desde'] ?? null) {
                            $indicadores[] = 'Desde: ' . \Carbon\Carbon::parse($data['desde'])->format('d/m/Y');
                        }

                        if ($data['hasta'] ?? null) {
                            $indicadores[] = 'Hasta: ' . \Carbon\Carbon::parse($data['hasta'])->format('d/m/Y');
                        }

                        return $indicadores;
                    }),
            ])
            ->actions([

                Tables\Actions\Action::make('ver_ticket')
                    ->label('Ver ticket')
                    ->icon('heroicon-o-document')
                    ->url(fn(Package $record) => route('ticket.show', $record))
                    ->openUrlInNewTab(),

                Tables\Actions\Action::make('reimprimir')
                    ->label('Reimprimir')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->modalHeading('Reimprimir')
                    ->modalSubmitActionLabel('Imprimir')
                    ->form([
                        Forms\Components\Radio::make('que')
                            ->label('¿Qué quieres imprimir?')
                            ->options([
                                'ticket' => 'Solo el ticket del remitente (todo el recibo)',
                                'todo' => 'Ticket del remitente y talones de todo el recibo',
                                'talones' => 'Solo los talones de ESTE paquete',
                            ])
                            ->default('ticket')
                            ->required(),
                    ])
                    ->action(function (Package $record, array $data) {
                        try {
                            $recibo = TicketTermico::paquetesDelRecibo($record);

                            match ($data['que']) {
                                'todo' => TicketTermico::imprimir($recibo),
                                'ticket' => TicketTermico::imprimir($recibo, conTalones: false),
                                'talones' => TicketTermico::imprimir(collect([$record]), conTalones: true, conRecibo: false),
                            };

                            logger()->info('Reimpresion de tickets', [
                                'usuario' => auth()->id(),
                                'paquete' => $record->id,
                                'que' => $data['que'],
                            ]);

                            Notification::make()
                                ->title('Enviado a la impresora')
                                ->success()
                                ->send();
                        } catch (\Throwable $e) {
                            report($e);

                            Notification::make()
                                ->title('No se pudo imprimir')
                                ->body('Revisa que la impresora esté encendida y con papel.')
                                ->danger()
                                ->send();
                        }
                    }),

                Tables\Actions\Action::make('reenviar_comprobante')
                    ->label('Reenviar')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('gray')
                    ->visible(fn(Package $record) => config('encarbox.whatsapp_enabled') && $record->remitente_confirmo_whatsapp)
                    ->requiresConfirmation()
                    ->modalHeading('Reenviar comprobante por WhatsApp')
                    ->modalDescription(fn(Package $record) => "Se enviará de nuevo al REMITENTE, número {$record->remitente_telefono}")
                    ->action(function (Package $record) {
                        $enviado = $record->enviarConfirmacionARemitenteSiAplica();

                        if ($enviado) {
                            Notification::make()
                                ->title('Comprobante reenviado correctamente')
                                ->success()
                                ->send();
                        } else {
                            Notification::make()
                                ->title('No se pudo reenviar el comprobante')
                                ->body('Verifica el número del remitente o que el servicio de WhatsApp esté activo.')
                                ->danger()
                                ->send();
                        }
                    }),
                Tables\Actions\Action::make('ajustar_cobro')
                    ->label('Ajustar cobro')
                    ->icon('heroicon-o-scale')
                    ->color('gray')
                    ->visible(fn() => auth()->user()?->hasRole('admin'))
                    ->modalHeading('Ajustar cobro')
                    ->modalDescription('Registra una corrección de dinero. Queda en el libro de caja con tu nombre y el motivo; el cobro original no se modifica.')
                    ->modalSubmitActionLabel('Registrar ajuste')
                    ->form([
                        Forms\Components\TextInput::make('monto')
                            ->label('Monto del ajuste (Bs)')
                            ->numeric()
                            ->required()
                            ->rule('not_in:0')
                            ->helperText('Positivo: cobraste de más o de menos y entra dinero. Negativo: devolución o corrección que sale dinero.'),
                        Forms\Components\ToggleButtons::make('metodo')
                            ->label('Método')
                            ->options(self::METODOS_PAGO)
                            ->default('efectivo')
                            ->inline()
                            ->required(),
                        Forms\Components\TextInput::make('motivo')
                            ->label('Motivo')
                            ->required()
                            ->minLength(5)
                            ->maxLength(160),
                    ])
                    ->action(function (Package $record, array $data) {
                        Movimiento::create([
                            'tipo' => 'ajuste',
                            'package_id' => $record->id,
                            'codigo' => $record->codigo,
                            'lote' => $record->lote,
                            'monto' => round((float) $data['monto'], 2),
                            'metodo' => $data['metodo'],
                            'concepto' => 'Ajuste de cobro',
                            'nota' => trim($data['motivo']),
                        ]);

                        Notification::make()
                            ->title('Ajuste registrado en el libro de caja')
                            ->success()
                            ->send();
                    }),
                Tables\Actions\ViewAction::make()
                    ->label('Detalle'),
                Tables\Actions\EditAction::make()
                    ->visible(fn() => auth()->user()?->hasRole('admin')),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return auth()->user()?->hasRole('admin') ?? false;
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPackages::route('/'),
            'create' => Pages\CreatePackage::route('/create'),
            'edit' => Pages\EditPackage::route('/{record}/edit'),
        ];
    }
    public static function getNavigationBadge(): ?string
    {
        $vencidos = static::getModel()::query()
            ->where('estado', 'pendiente')
            ->where('created_at', '<', now()->subDays((int) config('encarbox.sitio.plazo_custodia_dias', 30))->startOfDay())
            ->count();

        return $vencidos > 0 ? (string) $vencidos : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Paquetes con más de 30 días sin retirar';
    }
}