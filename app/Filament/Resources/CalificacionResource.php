<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CalificacionResource\Pages;
use App\Models\Calificacion;
use App\Support\Permisos;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Reportes → Calificaciones (3 de diciembre): lo que calificaron los clientes en el seguimiento de su paquete
 * entregado (App\Services\Calificaciones). Solo los administradores. Solo se mira.
 */
class CalificacionResource extends Resource
{
    protected static ?string $model = Calificacion::class;

    protected static ?string $navigationGroup = 'Reportes';

    protected static ?string $navigationIcon = 'heroicon-o-star';

    protected static ?string $navigationLabel = 'Calificaciones';

    protected static ?string $modelLabel = 'calificación';

    protected static ?string $pluralModelLabel = 'Calificaciones de los clientes';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'calificaciones';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return Permisos::puede(Permisos::VER_REPORTES);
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
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['paquete:id,codigo,destinatario_nombre', 'entregadoPor:id,name']))
            ->defaultSort('created_at', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                Tables\Columns\TextColumn::make('estrellas')
                    ->label('Estrellas')
                    ->formatStateUsing(fn (Calificacion $record): string => $record->estrellasTexto())
                    ->color(fn (Calificacion $record): string => $record->estrellas <= 2 ? 'danger' : ($record->estrellas === 3 ? 'warning' : 'success'))
                    ->size(Tables\Columns\TextColumn\TextColumnSize::Large)
                    ->description(fn (Calificacion $record): ?string => $record->comentario)
                    ->wrap()
                    ->sortable()
                    ->extraAttributes(['style' => 'max-width: 30rem']),

                Tables\Columns\TextColumn::make('codigo')
                    ->label('Paquete')
                    ->description(fn (Calificacion $record): ?string => $record->paquete?->destinatario_nombre ?? 'El paquete se borró')
                    ->searchable(),

                Tables\Columns\TextColumn::make('entrega')
                    ->label('Entrega')
                    ->formatStateUsing(fn (?string $state): string => $state === 'domicilio' ? 'A domicilio' : 'En la oficina')
                    ->description(fn (Calificacion $record): ?string => $record->entregadoPor?->name),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Cuándo')
                    ->formatStateUsing(fn (Calificacion $record): string => ErrorSistemaResource::cuando($record->created_at))
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('estrellas')
                    ->label('Estrellas')
                    ->options([5 => '5 estrellas', 4 => '4 estrellas', 3 => '3 estrellas', 2 => '2 estrellas', 1 => '1 estrella']),
                Tables\Filters\SelectFilter::make('entrega')
                    ->label('Entrega')
                    ->options(['oficina' => 'En la oficina', 'domicilio' => 'A domicilio']),
                Tables\Filters\Filter::make('con_comentario')
                    ->label('Con comentario')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('comentario')),
            ])
            ->emptyStateHeading('Todavía no hay calificaciones')
            ->emptyStateDescription('Los clientes califican en el seguimiento de su paquete, cuando ya se les entregó.');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCalificaciones::route('/'),
        ];
    }
}
