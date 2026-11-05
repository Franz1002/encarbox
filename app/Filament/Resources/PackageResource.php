<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PackageResource\Pages;
use App\Filament\Resources\PackageResource\RelationManagers;
use App\Models\Package;
use App\Support\Telefono;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontFamily;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Filament\Notifications\Notification;

class PackageResource extends Resource
{
    protected static ?string $model = Package::class;
    protected static ?string $modelLabel = 'Paquete';
    protected static ?string $pluralModelLabel = 'Paquetes';
    protected static ?string $navigationLabel = 'Paquetes';
    protected static ?string $navigationIcon = 'heroicon-o-rectangle-stack';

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
                            ->helperText('Bolivia: 8 dígitos (71234567). Otro país: +código y número (+54 9 11 2345 6789)'),
                        Forms\Components\Checkbox::make('remitente_confirmo_whatsapp')
                            ->label('El remitente ya nos escribió por WhatsApp (últimas 24h)')
                            ->helperText('Márcalo solo si el remitente te contactó primero por WhatsApp')
                            ->default(false)
                            ->visible(fn () => config('encarbox.whatsapp_enabled')),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Destinatario')
                    ->icon('heroicon-o-user')
                    ->schema([
                        Forms\Components\TextInput::make('destinatario_nombre')
                            ->label('Nombre')
                            ->required(),
                        Forms\Components\TextInput::make('destinatario_telefono')
                            ->label('Celular')
                            ->tel()
                            ->required()
                            ->rule(Telefono::regla())
                            ->helperText('Bolivia: 8 dígitos (71234567). Otro país: +código y número (+54 9 11 2345 6789)'),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Paquete')
                    ->icon('heroicon-o-cube')
                    ->schema([
                        Forms\Components\Textarea::make('descripcion')
                            ->label('Descripción del paquete')
                            ->required()
                            ->rows(2)
                            ->columnSpanFull(),

                        Forms\Components\TextInput::make('ubicacion')
                            ->label('Ubicación / casillero')
                            ->placeholder('Ej: Local 25'),

                        Forms\Components\TextInput::make('costo_almacenaje')
                            ->label('Costo de almacenaje')
                            ->numeric()
                            ->prefix('Bs.')
                            ->required(),
                    ])
                    ->columns(2),

                Forms\Components\Placeholder::make('codigo_info')
                    ->label('Código')
                    ->content('Se genera automáticamente al guardar')
                    ->visibleOn('create'),

                Forms\Components\TextInput::make('codigo')
                    ->label('Código')
                    ->disabled()
                    ->extraInputAttributes(['class' => 'eb-mono'])
                    ->visibleOn('edit'),

                Forms\Components\Select::make('estado')
                    ->options([
                        'pendiente' => 'Pendiente',
                        'entregado' => 'Entregado',
                        'abandonado' => 'Abandonado',
                    ])
                    ->default('pendiente')
                    ->required()
                    ->visibleOn('edit'),
            ]);
    }

    public static function infolist(\Filament\Infolists\Infolist $infolist): \Filament\Infolists\Infolist
    {
        return $infolist->schema([
            \Filament\Infolists\Components\Section::make('Datos del paquete')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('codigo')->label('Código'),
                    \Filament\Infolists\Components\TextEntry::make('estado')->badge(),
                    \Filament\Infolists\Components\TextEntry::make('descripcion')->label('Descripción'),
                    \Filament\Infolists\Components\TextEntry::make('ubicacion')->label('Ubicación'),
                    \Filament\Infolists\Components\TextEntry::make('costo_almacenaje')->label('Costo')->money('BOB'),
                ])->columns(2),

            \Filament\Infolists\Components\Section::make('Remitente')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('remitente_nombre')->label('Nombre'),
                    \Filament\Infolists\Components\TextEntry::make('remitente_telefono')->label('Celular'),
                    \Filament\Infolists\Components\TextEntry::make('remitente_confirmo_whatsapp')
                        ->label('Confirmó WhatsApp')
                        ->badge()
                        ->formatStateUsing(fn ($state) => $state ? 'Sí' : 'No')
                        ->visible(fn () => config('encarbox.whatsapp_enabled')),
                ])->columns(3),

            \Filament\Infolists\Components\Section::make('Destinatario')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('destinatario_nombre')->label('Nombre'),
                    \Filament\Infolists\Components\TextEntry::make('destinatario_telefono')->label('Celular'),
                ])->columns(2),

            \Filament\Infolists\Components\Section::make('Registro y entrega')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('created_at')->label('Registrado el')->dateTime('d/m/Y H:i'),
                    \Filament\Infolists\Components\TextEntry::make('registradoPor.name')->label('Registrado por'),
                    \Filament\Infolists\Components\TextEntry::make('fecha_entrega')->label('Entregado el')->dateTime('d/m/Y H:i')->placeholder('Aún no entregado'),
                    \Filament\Infolists\Components\TextEntry::make('entregadoPor.name')->label('Entregado por')->placeholder('—'),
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

                Tables\Columns\TextColumn::make('destinatario_nombre')
                    ->label('Destinatario')
                    ->searchable(),

                Tables\Columns\TextColumn::make('destinatario_telefono')
                    ->label('Celular')
                    ->searchable(),

                Tables\Columns\TextColumn::make('descripcion')
                    ->limit(30),

                Tables\Columns\TextColumn::make('costo_almacenaje')
                    ->label('Costo')
                    ->fontFamily(FontFamily::Mono)
                    ->money('BOB'),

                Tables\Columns\BadgeColumn::make('estado')
                    ->colors([
                        'warning' => 'pendiente',
                        'success' => 'entregado',
                        'danger' => 'abandonado',
                    ]),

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

                Tables\Filters\Filter::make('rango_fechas')
                    ->label('Rango de fechas')
                    ->form([
                        Forms\Components\DatePicker::make('desde')
                            ->label('Desde'),
                        Forms\Components\DatePicker::make('hasta')
                            ->label('Hasta'),
                    ])
                    ->query(fn ($query, array $data) => $query->entreFechas(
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

                Tables\Actions\ViewAction::make()
                    ->label('Detalle'),
                Tables\Actions\EditAction::make(),
            ])
            ->defaultSort('created_at', 'desc');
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
}