<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PackageResource\Pages;
use App\Filament\Resources\PackageResource\RelationManagers;
use App\Models\Package;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class PackageResource extends Resource
{
    protected static ?string $model = Package::class;

    protected static ?string $navigationIcon = 'heroicon-o-rectangle-stack';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Remitente')
                    ->schema([
                        Forms\Components\TextInput::make('remitente_nombre')
                            ->label('Nombre')
                            ->required(),
                        Forms\Components\TextInput::make('remitente_telefono')
                            ->label('Celular (WhatsApp)')
                            ->tel()
                            ->required(),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Destinatario')
                    ->schema([
                        Forms\Components\TextInput::make('destinatario_nombre')
                            ->label('Nombre')
                            ->required(),
                        Forms\Components\TextInput::make('destinatario_telefono')
                            ->label('Celular (WhatsApp)')
                            ->tel()
                            ->required(),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Paquete')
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

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('codigo')
                    ->searchable()
                    ->weight('bold')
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
                    ->money('BOB'),

                Tables\Columns\BadgeColumn::make('estado')
                    ->colors([
                        'warning' => 'pendiente',
                        'success' => 'entregado',
                        'danger' => 'abandonado',
                    ]),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Registrado')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('estado')
                    ->options([
                        'pendiente' => 'Pendiente',
                        'entregado' => 'Entregado',
                        'abandonado' => 'Abandonado',
                    ]),
            ])
            ->actions([
                Tables\Actions\Action::make('ver_ticket')
                    ->label('Ver ticket')
                    ->icon('heroicon-o-document')
                    ->url(fn(Package $record) => route('ticket.show', $record))
                    ->openUrlInNewTab(),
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
