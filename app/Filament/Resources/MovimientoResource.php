<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MovimientoResource\Pages;
use App\Models\Movimiento;
use App\Models\User;
use App\Services\SalidasCaja;
use App\Support\Permisos;
use Filament\Forms;
use Filament\Notifications\Notification;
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
                    ->description(fn (Movimiento $record): ?string => $record->corrige_id !== null ? $record->nota : null)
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
            // Al principio de la fila: la tabla es ancha, y al final no se veía sin deslizarla
            ->actions([static::accionCorregir()], position: Tables\Enums\ActionsPosition::BeforeColumns)
            ->groups([
                Group::make('fecha')->label('Día')->date()->collapsible(),
                Group::make('user_nombre')->label('Quién cobró')->collapsible(),
                Group::make('tipo')->label('Tipo')->collapsible(),
                Group::make('metodo')->label('Método')->collapsible(),
            ])
            ->defaultSort('fecha', 'desc')
            ->paginated([25, 50, 100]);
    }

    /**
     * «Corregir» un gasto o un retiro mal anotado (App\Services\SalidasCaja::corregir, 22 de diciembre): solo un
     * administrador. El movimiento queda como está y la corrección va aparte.
     */
    private static function accionCorregir(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('corregir')
            ->label('Corregir')
            ->icon('heroicon-m-pencil-square')
            ->visible(fn (Movimiento $record): bool => SalidasCaja::puedeCorregir($record))
            ->authorize(fn (Movimiento $record): bool => SalidasCaja::puedeCorregir($record))
            ->modalHeading(fn (Movimiento $record): string => $record->tipo === 'gasto' ? 'Corregir el gasto' : 'Corregir el retiro')
            ->modalDescription(fn (Movimiento $record): string => '«' . $record->concepto . '», del ' . $record->fecha->format('d/m/Y') . '. Pon cómo tendría que haber quedado. '
                . 'Lo de antes no se borra: la corrección queda aparte, con tu nombre.'
                . (SalidasCaja::yaSeCerro($record) ? ' La caja de ese día ya se cerró: se corrigen los informes, pero no el efectivo de hoy, porque esa plata ya se contó.' : ''))
            ->modalWidth('lg')
            ->modalSubmitActionLabel('Guardar la corrección')
            ->fillForm(fn (Movimiento $record): array => SalidasCaja::comoQuedo($record))
            ->form(fn (Movimiento $record): array => [
                Forms\Components\ToggleButtons::make('tipo')
                    ->label('¿Qué era?')
                    ->options(['gasto' => 'Un gasto', 'retiro' => 'Un retiro'])
                    ->inline()
                    ->required()
                    ->in(Movimiento::SALIDAS)
                    ->live(),
                Forms\Components\Select::make('categoria')
                    ->label('Categoría')
                    ->options(Movimiento::CATEGORIAS)
                    ->native(true)
                    ->required(fn (Forms\Get $get): bool => $get('tipo') === 'gasto')
                    ->in(array_keys(Movimiento::CATEGORIAS))
                    ->visible(fn (Forms\Get $get): bool => $get('tipo') === 'gasto'),
                Forms\Components\TextInput::make('monto')
                    ->label('¿Cuánto fue? (Bs)')
                    ->helperText('0 si no salió nada.')
                    ->numeric()
                    ->inputMode('decimal')
                    ->minValue(0)
                    ->maxValue(SalidasCaja::MAXIMO)
                    ->required(),
                Forms\Components\ToggleButtons::make('de_donde')
                    ->label('¿De dónde salió?')
                    ->options(SalidasCaja::DE_DONDE)
                    ->inline()
                    ->required()
                    ->in(array_keys(SalidasCaja::DE_DONDE))
                    ->visible(! SalidasCaja::yaSeCerro($record)),
                Forms\Components\TextInput::make('motivo')
                    ->label('¿Por qué se corrige?')
                    ->placeholder('Por ejemplo, «Se escribió 80 y eran 8»')
                    ->required()
                    ->minLength(3)
                    ->maxLength(SalidasCaja::LARGO),
            ])
            ->action(function (Movimiento $record, array $data, Tables\Actions\Action $action): void {
                try {
                    SalidasCaja::corregir($record, (string) $data['tipo'], (float) $data['monto'], $data['de_donde'] ?? null, (string) $data['motivo'], $data['categoria'] ?? null);
                } catch (\InvalidArgumentException $e) {
                    Notification::make()->title('No se pudo corregir')->body($e->getMessage())->warning()->send();
                    $action->halt();
                }

                Notification::make()->title('Corrección guardada')->success()->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMovimientos::route('/'),
        ];
    }
}