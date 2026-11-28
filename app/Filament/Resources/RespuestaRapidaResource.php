<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RespuestaRapidaResource\Pages\ListRespuestasRapidas;
use App\Models\RespuestaRapida;
use App\Support\Permisos;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * WhatsApp → Respuestas rápidas (28 de noviembre, a pedido de Franz): los textos que se repiten, para mandarlos en
 * Conversaciones con el ⚡ sin escribirlos cada vez. Los arma y cambia un administrador; caja los usa. {nombre} y
 * {paquete} se cambian por los del cliente (RespuestaRapida::para). El orden de la lista es el del ⚡.
 */
class RespuestaRapidaResource extends Resource
{
    protected static ?string $model = RespuestaRapida::class;

    protected static ?string $navigationIcon = 'heroicon-o-bolt';

    protected static ?string $navigationGroup = 'WhatsApp';

    protected static ?string $navigationLabel = 'Respuestas rápidas';

    protected static ?string $modelLabel = 'respuesta rápida';

    protected static ?string $pluralModelLabel = 'respuestas rápidas';

    protected static ?string $slug = 'whatsapp/respuestas-rapidas';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return Permisos::puede(Permisos::CAMBIAR_AJUSTES);
    }

    public static function canCreate(): bool
    {
        return Permisos::puede(Permisos::CAMBIAR_AJUSTES);
    }

    public static function canEdit(Model $record): bool
    {
        return Permisos::puede(Permisos::CAMBIAR_AJUSTES);
    }

    public static function canDelete(Model $record): bool
    {
        return Permisos::puede(Permisos::CAMBIAR_AJUSTES);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            TextInput::make('titulo')
                ->label('Título')
                ->helperText('Corto: es lo que se ve en la lista del ⚡.')
                ->required()
                ->maxLength(40),
            Textarea::make('texto')
                ->label('Texto')
                ->helperText('De «usted», como todo lo que recibe el cliente. {nombre} se cambia por su primer nombre, {paquete} por el número de su paquete y {horario} por el horario de atención («de lunes a viernes de 9:00 a 19:00, los sábados…»).')
                ->required()
                ->maxLength(1000)
                ->rows(5)
                ->autosize(),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('orden')
            ->reorderable('orden')
            ->paginated(false)
            ->emptyStateHeading('Todavía no hay respuestas rápidas')
            ->emptyStateDescription('Crea una con «Nueva respuesta rápida»: aparece en Conversaciones, en el ⚡.')
            ->columns([
                TextColumn::make('titulo')
                    ->label('Título')
                    ->weight('semibold'),
                TextColumn::make('texto')
                    ->label('Texto')
                    ->wrap()
                    ->lineClamp(3),
            ])
            ->actions([
                EditAction::make()->modalWidth('lg'),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRespuestasRapidas::route('/'),
        ];
    }
}
