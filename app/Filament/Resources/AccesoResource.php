<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AccesoResource\Pages;
use App\Models\Acceso;
use App\Models\User;
use App\Support\Permisos;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Seguridad → Accesos: el registro de accesos (App\Models\Acceso). Solo lo ve el superusuario (la tabla de
 * permisos del 17 de noviembre). Solo se mira: nadie lo cambia ni lo borra.
 */
class AccesoResource extends Resource
{
    protected static ?string $model = Acceso::class;

    protected static ?string $navigationGroup = 'Seguridad';

    protected static ?string $navigationIcon = 'heroicon-o-finger-print';

    protected static ?string $navigationLabel = 'Accesos';

    protected static ?string $modelLabel = 'acceso';

    protected static ?string $pluralModelLabel = 'Registro de accesos';

    // "Registro de accesos", no "Registro De Accesos" (Filament pone mayúscula a cada palabra del título)
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'accesos';

    // Después de Usuarios (90): así el grupo Seguridad va al final del menú
    protected static ?int $navigationSort = 91;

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

    /** En el menú: lo sospechoso de las últimas 24 horas. */
    public static function getNavigationBadge(): ?string
    {
        $cantidad = Acceso::query()->where('sospechoso', true)->where('created_at', '>=', now()->subDay())->count();

        return $cantidad > 0 ? (string) $cantidad : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Accesos sospechosos en las últimas 24 horas';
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

                Tables\Columns\TextColumn::make('tipo')
                    ->label('Qué')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => Acceso::TIPOS[$state][0] ?? $state)
                    // Lo sospechoso va en rojo, también una entrada ("Entró" en verde no llamaría la atención)
                    ->color(fn (string $state, Acceso $record): string => $record->sospechoso ? 'danger' : (Acceso::TIPOS[$state][1] ?? 'gray'))
                    ->icon(fn (Acceso $record): ?string => $record->sospechoso ? 'heroicon-m-exclamation-triangle' : null)
                    ->tooltip(fn (Acceso $record): ?string => $record->sospechoso ? 'Sospechoso' : null)
                    // El detalle va debajo, y no en una columna aparte: así se lee también en el celular
                    ->description(fn (Acceso $record): ?string => $record->detalle)
                    ->wrap()
                    ->extraAttributes(['style' => 'max-width: 24rem']),

                // La cuenta; si el correo escrito no tiene cuenta, el correo. Las consultas del seguimiento y los enlaces
                // de los vendedores no tienen cuenta
                Tables\Columns\TextColumn::make('quien')
                    ->label('Quién')
                    ->state(fn (Acceso $record): string => $record->usuario?->name ?? $record->correo
                        ?? match (true) {
                            str_starts_with((string) $record->tipo, 'seguimiento') => 'Seguimiento en la web',
                            str_starts_with((string) $record->tipo, 'vendedor') => 'Enlace de un vendedor',
                            default => '—',
                        })
                    ->description(fn (Acceso $record): ?string => $record->usuario === null && $record->correo !== null ? 'Sin cuenta con ese correo' : null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $q) => $q
                        ->where('correo', 'like', "%{$search}%")
                        ->orWhereHas('usuario', fn (Builder $u) => $u->where('name', 'like', "%{$search}%")))),

                Tables\Columns\TextColumn::make('ip')
                    ->label('Conexión')
                    ->searchable()
                    ->visibleFrom('md'),

                Tables\Columns\TextColumn::make('equipo')
                    ->label('Equipo')
                    ->visibleFrom('md'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('tipo')
                    ->label('Qué')
                    ->options(collect(Acceso::TIPOS)->map(fn (array $tipo): string => $tipo[0])->all()),

                Tables\Filters\SelectFilter::make('user_id')
                    ->label('Cuenta')
                    ->options(fn () => User::query()->orderBy('name')->pluck('name', 'id')),

                Tables\Filters\TernaryFilter::make('sospechoso')
                    ->label('Sospechosos')
                    ->trueLabel('Solo los sospechosos')
                    ->falseLabel('Sin los sospechosos'),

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
            'index' => Pages\ListAccesos::route('/'),
        ];
    }
}
