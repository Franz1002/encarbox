<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CierreCajaResource\Pages;
use App\Models\CierreCaja;
use App\Services\TicketTermico;
use App\Support\Permisos;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontFamily;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CierreCajaResource extends Resource
{
    protected static ?string $model = CierreCaja::class;
    protected static ?string $modelLabel = 'Cierre de caja';
    protected static ?string $pluralModelLabel = 'Cierres de caja';
    protected static ?string $navigationLabel = 'Cierre de caja';
    protected static ?string $navigationGroup = 'Caja';

    protected static ?int $navigationSort = 1;
    protected static ?string $navigationIcon = 'heroicon-o-lock-closed';

    // Pueden entrar administradores y cajeros; los cierres se crean con el botón "Cerrar caja"
    public static function canViewAny(): bool
    {
        return Permisos::puede(Permisos::VER_CAJA);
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

    /**
     * Todos ven todos los cierres, hechos por quien sea. Hasta el 2 de diciembre cada cajero veía solo los suyos; ese
     * día Franz pidió que todos vean lo mismo, como en Inicio y en «Caja ahora».
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery();
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Cierre de caja')
                ->schema([
                    TextEntry::make('created_at')->label('Fecha del cierre')->dateTime('d/m/Y H:i'),
                    TextEntry::make('user_nombre')->label('Cajero'),
                    TextEntry::make('primer_fecha')->label('Primer movimiento')->dateTime('d/m/Y H:i')->placeholder('—'),
                    TextEntry::make('ultima_fecha')->label('Último movimiento')->dateTime('d/m/Y H:i')->placeholder('—'),
                    TextEntry::make('nota')->label('Nota')->placeholder('—')->columnSpanFull(),
                    TextEntry::make('detalle')
                        ->label('Detalle')
                        ->state(fn (CierreCaja $record) => CierreCaja::resumenHtml($record->comoCalculo()))
                        ->html()
                        ->columnSpanFull(),
                    TextEntry::make('salidas')
                        ->label('Gastos y retiros')
                        ->state(fn (CierreCaja $record) => CierreCaja::salidasHtml($record->comoCalculo()))
                        ->html()
                        ->visible(fn (CierreCaja $record): bool => $record->comoCalculo()['lista_salidas'] !== [])
                        ->columnSpanFull(),
                ])
                ->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Cierre')
                    ->dateTime('d/m/Y H:i')
                    ->fontFamily(FontFamily::Mono)
                    ->sortable(),

                // De qué caja, solo mirando todas las sucursales (V4, parte 4c)
                Tables\Columns\TextColumn::make('sucursal.nombre')
                    ->label('Sucursal')
                    ->visible(fn (): bool => \App\Services\Sucursales::hayVarias() && \App\Services\Sucursales::filtro() === null),

                Tables\Columns\TextColumn::make('user_nombre')
                    ->label('Cajero')
                    ->searchable(),

                Tables\Columns\TextColumn::make('movimientos')
                    ->label('Mov.')
                    ->alignEnd(),

                Tables\Columns\TextColumn::make('efectivo_esperado')
                    ->label('Esperado')
                    ->money('BOB')
                    ->fontFamily(FontFamily::Mono),

                Tables\Columns\TextColumn::make('efectivo_contado')
                    ->label('Contado')
                    ->money('BOB')
                    ->fontFamily(FontFamily::Mono),

                Tables\Columns\TextColumn::make('diferencia')
                    ->label('Diferencia')
                    ->badge()
                    ->color(fn ($state) => abs((float) $state) < 0.005 ? 'success' : ((float) $state > 0 ? 'warning' : 'danger'))
                    ->formatStateUsing(fn ($state) => abs((float) $state) < 0.005
                        ? 'Cuadra'
                        : ((float) $state > 0 ? 'Sobran ' : 'Faltan ') . 'Bs ' . number_format(abs((float) $state), 2)),

                Tables\Columns\TextColumn::make('retiro')
                    ->label('Retiro')
                    ->money('BOB')
                    ->fontFamily(FontFamily::Mono)
                    ->toggleable(),

                Tables\Columns\TextColumn::make('fondo_final')
                    ->label('Queda en caja')
                    ->money('BOB')
                    ->fontFamily(FontFamily::Mono)
                    ->toggleable(),

                Tables\Columns\TextColumn::make('nota')
                    ->label('Nota')
                    ->limit(30)
                    ->tooltip(fn (CierreCaja $record) => $record->nota)
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('user_id')
                    ->label('Cajero')
                    ->options(fn () => \App\Models\User::orderBy('name')->pluck('name', 'id')),

                Tables\Filters\TernaryFilter::make('con_diferencia')
                    ->label('Diferencias')
                    ->placeholder('Todos')
                    ->trueLabel('Solo con diferencia')
                    ->falseLabel('Solo los que cuadran')
                    ->queries(
                        true: fn (Builder $query) => $query->where('diferencia', '!=', 0),
                        false: fn (Builder $query) => $query->where('diferencia', 0),
                        blank: fn (Builder $query) => $query,
                    ),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->label('Detalle'),

                Tables\Actions\Action::make('imprimir')
                    ->label('Imprimir')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->action(function (CierreCaja $record) {
                        try {
                            TicketTermico::imprimirCierre($record);

                            Notification::make()->title('Enviado a la impresora')->success()->send();
                        } catch (\Throwable $e) {
                            report($e);

                            Notification::make()
                                ->title('No se pudo imprimir')
                                ->body('Revisa que la impresora esté encendida y con papel.')
                                ->danger()
                                ->send();
                        }
                    }),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCierres::route('/'),
        ];
    }
}