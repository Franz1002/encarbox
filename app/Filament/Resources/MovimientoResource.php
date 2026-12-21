<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MovimientoResource\Pages;
use App\Models\Movimiento;
use App\Models\User;
use App\Support\Permisos;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontFamily;
use Filament\Tables;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class MovimientoResource extends Resource
{
    protected static ?string $model = Movimiento::class;
    protected static ?string $modelLabel = 'Movimiento';
    protected static ?string $pluralModelLabel = 'Libro de caja';
    protected static ?string $navigationLabel = 'Libro de caja';
    protected static ?string $navigationGroup = 'Caja';

    protected static ?int $navigationSort = 2;
    protected static ?string $navigationIcon = 'heroicon-o-book-open';

    // Solo lectura: lo ven los administradores y caja (App\Support\Permisos). Nadie lo edita ni lo borra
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

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('fecha')
                    ->label('Fecha')
                    ->dateTime('d/m/Y H:i')
                    ->fontFamily(FontFamily::Mono)
                    ->sortable(),

                // De qué caja, solo mirando todas las sucursales (V4, parte 4c)
                Tables\Columns\TextColumn::make('sucursal.nombre')
                    ->label('Sucursal')
                    ->visible(fn (): bool => \App\Services\Sucursales::hayVarias() && \App\Services\Sucursales::filtro() === null),

                Tables\Columns\TextColumn::make('tipo')
                    ->label('Tipo')
                    ->badge()
                    // Una salida, con su categoría: «Gasto · Transporte» (App\Services\SalidasCaja)
                    ->formatStateUsing(fn ($state, Movimiento $record) => \App\Services\SalidasCaja::etiqueta($record))
                    ->color(fn (string $state) => match ($state) {
                        'registro' => 'success',
                        'recargo' => 'warning',
                        'domicilio' => 'info',
                        'ajuste', 'retiro' => 'danger',
                        default => 'gray',
                    })
                    // La foto del recibo de una salida, si la tiene
                    ->url(fn (Movimiento $record): ?string => filled($record->comprobante)
                        ? route('filament.admin.caja.salida.recibo', ['movimiento' => $record->getKey()])
                        : null, shouldOpenInNewTab: true)
                    ->icon(fn (Movimiento $record): ?string => filled($record->comprobante) ? 'heroicon-m-paper-clip' : null),

                Tables\Columns\TextColumn::make('codigo')
                    ->label('Código')
                    ->fontFamily(FontFamily::Mono)
                    ->searchable(),

                Tables\Columns\TextColumn::make('lote')
                    ->label('Recibo')
                    ->searchable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('concepto')
                    ->label('Concepto')
                    ->limit(40)
                    ->tooltip(fn (Movimiento $record) => $record->nota ?: $record->concepto)
                    ->searchable(),

                Tables\Columns\TextColumn::make('user_nombre')
                    ->label('Cobró')
                    ->searchable(),

                Tables\Columns\TextColumn::make('metodo')
                    ->label('Método')
                    ->badge()
                    ->formatStateUsing(fn ($state) => PackageResource::METODOS_PAGO[$state] ?? $state)
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('monto')
                    ->label('Monto')
                    ->fontFamily(FontFamily::Mono)
                    ->money('BOB')
                    ->alignEnd()
                    ->summarize(Sum::make()->label('Total')->money('BOB')),

                Tables\Columns\IconColumn::make('modificado')
                    ->label('Modificado')
                    ->boolean()
                    ->trueIcon('heroicon-o-exclamation-triangle')
                    ->falseIcon('heroicon-o-minus')
                    ->trueColor('warning')
                    ->falseColor('gray')
                    ->tooltip(fn (Movimiento $record) => $record->modificado
                        ? 'Calculado: Bs ' . number_format((float) $record->calculado, 2) . ' · ' . $record->nota
                        : null),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('periodo')
                    ->label('Período')
                    ->options([
                        'hoy' => 'Hoy',
                        'ayer' => 'Ayer',
                        'semana' => 'Esta semana',
                        'mes' => 'Este mes',
                        'mes_anterior' => 'Mes anterior',
                        'todo' => 'Todo el tiempo',
                    ])
                    ->default('hoy')
                    ->selectablePlaceholder(false)
                    ->query(function ($query, array $data) {
                        return match ($data['value'] ?? null) {
                            'hoy' => $query->entreFechas(today()->toDateString(), today()->toDateString()),
                            'ayer' => $query->entreFechas(today()->subDay()->toDateString(), today()->subDay()->toDateString()),
                            'semana' => $query->entreFechas(now()->startOfWeek()->toDateString(), today()->toDateString()),
                            'mes' => $query->entreFechas(now()->startOfMonth()->toDateString(), today()->toDateString()),
                            'mes_anterior' => $query->entreFechas(
                                now()->subMonthNoOverflow()->startOfMonth()->toDateString(),
                                now()->subMonthNoOverflow()->endOfMonth()->toDateString()
                            ),
                            default => $query,
                        };
                    }),

                Tables\Filters\Filter::make('rango')
                    ->label('Fechas exactas')
                    ->form([
                        Forms\Components\DatePicker::make('desde')->label('Desde'),
                        Forms\Components\DatePicker::make('hasta')->label('Hasta'),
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

                Tables\Filters\SelectFilter::make('tipo')
                    ->label('Tipo')
                    ->options(Movimiento::TIPOS),

                Tables\Filters\SelectFilter::make('metodo')
                    ->label('Método')
                    ->options(PackageResource::METODOS_PAGO),

                Tables\Filters\SelectFilter::make('user_id')
                    ->label('Cobró')
                    ->options(fn () => User::orderBy('name')->pluck('name', 'id')),

                Tables\Filters\TernaryFilter::make('modificado')
                    ->label('Montos modificados')
                    ->placeholder('Todos')
                    ->trueLabel('Solo modificados')
                    ->falseLabel('Sin modificar'),
            ])
            ->groups([
                Group::make('fecha')->label('Día')->date()->collapsible(),
                Group::make('user_nombre')->label('Quién cobró')->collapsible(),
                Group::make('tipo')->label('Tipo')->collapsible(),
                Group::make('metodo')->label('Método')->collapsible(),
            ])
            ->defaultSort('fecha', 'desc')
            ->paginated([25, 50, 100]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMovimientos::route('/'),
        ];
    }
}