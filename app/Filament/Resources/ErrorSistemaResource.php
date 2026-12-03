<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ErrorSistemaResource\Pages;
use App\Models\ErrorSistema;
use App\Services\ErroresSistema;
use App\Support\Domicilio;
use App\Support\Permisos;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Seguridad → Errores (3 de diciembre): los errores del sistema, uno por tipo, con cuántas veces pasaron
 * (App\Services\ErroresSistema). Solo el superusuario. «Ya está resuelto» los cierra; no se borran a mano.
 */
class ErrorSistemaResource extends Resource
{
    protected static ?string $model = ErrorSistema::class;

    protected static ?string $navigationGroup = 'Seguridad';

    protected static ?string $navigationIcon = 'heroicon-o-bug-ant';

    protected static ?string $navigationLabel = 'Errores';

    protected static ?string $modelLabel = 'error';

    protected static ?string $pluralModelLabel = 'Errores del sistema';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'errores';

    protected static ?int $navigationSort = 93;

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

    public static function getNavigationBadge(): ?string
    {
        $abiertos = ErroresSistema::abiertos();

        return $abiertos > 0 ? (string) $abiertos : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Errores sin resolver';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('ultima_at', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                Tables\Columns\TextColumn::make('mensaje')
                    ->label('Qué pasó')
                    ->formatStateUsing(fn (ErrorSistema $record): string => $record->claseCorta())
                    ->weight('bold')
                    ->description(fn (ErrorSistema $record): string => $record->mensaje)
                    ->wrap()
                    ->searchable(['mensaje', 'clase'])
                    ->extraAttributes(['style' => 'max-width: 34rem']),

                Tables\Columns\TextColumn::make('donde')
                    ->label('Dónde')
                    ->description(fn (ErrorSistema $record): ?string => $record->archivo ? $record->archivo . ':' . $record->linea : null)
                    ->wrap()
                    ->visibleFrom('md'),

                Tables\Columns\TextColumn::make('veces')
                    ->label('Veces')
                    ->numeric()
                    ->sortable(),

                Tables\Columns\TextColumn::make('ultima_at')
                    ->label('La última')
                    ->formatStateUsing(fn (ErrorSistema $record): string => self::cuando($record->ultima_at))
                    ->description(fn (ErrorSistema $record): ?string => $record->veces > 1 ? 'La primera: ' . self::cuando($record->primera_at) : null)
                    ->sortable(),

                Tables\Columns\TextColumn::make('resuelto_at')
                    ->label('Estado')
                    ->badge()
                    ->state(fn (ErrorSistema $record): string => $record->resuelto_at ? 'Resuelto' : 'Sin resolver')
                    ->color(fn (ErrorSistema $record): string => $record->resuelto_at ? 'success' : 'danger')
                    ->description(fn (ErrorSistema $record): ?string => $record->resuelto_at
                        ? trim(($record->resueltoPor?->name ?? '') . ' · ' . self::cuando($record->resuelto_at), ' ·')
                        : null),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('resueltos')
                    ->label('Estado')
                    ->placeholder('Todos')
                    ->trueLabel('Sin resolver')
                    ->falseLabel('Resueltos')
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNull('resuelto_at'),
                        false: fn (Builder $query): Builder => $query->whereNotNull('resuelto_at'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
            ])
            ->actions([
                Tables\Actions\Action::make('resolver')
                    ->label('Ya está resuelto')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (ErrorSistema $record): bool => $record->resuelto_at === null)
                    ->requiresConfirmation()
                    ->modalHeading('¿Ya está resuelto?')
                    ->modalDescription('Deja de verse entre los que faltan. Si vuelve a pasar, aparece de nuevo y te llega otro aviso.')
                    ->modalSubmitActionLabel('Sí, ya está')
                    ->action(function (ErrorSistema $record): void {
                        abort_unless(Permisos::esSuperusuario(), 403);
                        ErroresSistema::resolver($record, auth()->user());
                        Notification::make()->title('Listo: quedó como resuelto.')->success()->send();
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('resolverVarios')
                    ->label('Ya están resueltos')
                    ->icon('heroicon-o-check')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        abort_unless(Permisos::esSuperusuario(), 403);
                        $records->each(fn (ErrorSistema $e) => ErroresSistema::resolver($e, auth()->user()));
                        Notification::make()->title('Listo: quedaron como resueltos.')->success()->send();
                    }),
            ])
            ->emptyStateHeading('Sin errores')
            ->emptyStateDescription('Cuando algo falle en el sistema, aparece aquí y te llega un aviso a la campana.');
    }

    /** «hoy a las 14:52», «ayer a las 09:10», «el 1 de diciembre a las 18:05». */
    public static function cuando($fecha): string
    {
        if ($fecha === null) {
            return '';
        }

        $hora = $fecha->format('H:i');

        return match (true) {
            $fecha->isToday() => "hoy a las {$hora}",
            $fecha->isYesterday() => "ayer a las {$hora}",
            default => 'el ' . Domicilio::fechaLegible($fecha) . " a las {$hora}",
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListErroresSistema::route('/'),
        ];
    }
}
