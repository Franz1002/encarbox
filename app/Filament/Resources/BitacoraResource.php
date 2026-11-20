<?php

namespace App\Filament\Resources;

use App\Filament\Resources\BitacoraResource\Pages;
use App\Models\Bitacora;
use App\Models\User;
use App\Support\Permisos;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/**
 * Seguridad → Bitácora: quién cambió qué (App\Models\Bitacora). Solo la ve el superusuario (la tabla de
 * permisos del 17 de noviembre). Solo se mira: nadie la cambia ni la borra.
 */
class BitacoraResource extends Resource
{
    protected static ?string $model = Bitacora::class;

    protected static ?string $navigationGroup = 'Seguridad';

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationLabel = 'Bitácora';

    protected static ?string $modelLabel = 'cambio';

    protected static ?string $pluralModelLabel = 'Bitácora';

    // "Bitácora" tal cual (Filament pone mayúscula a cada palabra del título)
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'bitacora';

    // Después de Accesos (91)
    protected static ?int $navigationSort = 92;

    public static function canViewAny(): bool
    {
        return Permisos::esSuperusuario();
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
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('usuario'))
            ->defaultSort('created_at', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Cuándo')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),

                // Qué pasó y, debajo, lo que cambió: así se lee también en el celular
                Tables\Columns\TextColumn::make('descripcion')
                    ->label('Qué')
                    ->icon(fn (Bitacora $record): ?string => Bitacora::AREAS[$record->area][1] ?? null)
                    ->tooltip(fn (Bitacora $record): ?string => Bitacora::AREAS[$record->area][0] ?? null)
                    ->description(fn (Bitacora $record): ?HtmlString => ($lineas = $record->lineas()) !== []
                        ? new HtmlString(collect($lineas)->map(fn (string $linea): string => e($linea))->implode('<br>'))
                        : null)
                    ->wrap()
                    ->extraAttributes(['style' => 'max-width: 32rem'])
                    ->searchable(),

                Tables\Columns\TextColumn::make('quien')
                    ->label('Quién')
                    ->state(fn (Bitacora $record): string => $record->usuario?->name ?? 'Desde el servidor')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->whereHas('usuario', fn (Builder $u) => $u->where('name', 'like', "%{$search}%"))),

                Tables\Columns\TextColumn::make('ip')
                    ->label('Conexión')
                    ->placeholder('—')
                    ->visibleFrom('md'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('area')
                    ->label('Área')
                    ->options(collect(Bitacora::AREAS)->map(fn (array $area): string => $area[0])->all()),

                Tables\Filters\SelectFilter::make('user_id')
                    ->label('Quién')
                    ->options(fn () => User::query()->orderBy('name')->pluck('name', 'id')),

                Tables\Filters\Filter::make('fechas')
                    ->label('Fechas')
                    ->form([
                        Forms\Components\DatePicker::make('desde')->label('Desde'),
                        Forms\Components\DatePicker::make('hasta')->label('Hasta'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['desde'] ?? null, fn (Builder $q, $desde) => $q->where('created_at', '>=', Carbon::parse($desde)->startOfDay()))
                        ->when($data['hasta'] ?? null, fn (Builder $q, $hasta) => $q->where('created_at', '<=', Carbon::parse($hasta)->endOfDay())))
                    ->indicateUsing(fn (array $data): array => array_values(array_filter([
                        ($data['desde'] ?? null) ? 'Desde: ' . Carbon::parse($data['desde'])->format('d/m/Y') : null,
                        ($data['hasta'] ?? null) ? 'Hasta: ' . Carbon::parse($data['hasta'])->format('d/m/Y') : null,
                    ]))),
            ])
            ->actions([])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBitacora::route('/'),
        ];
    }
}
