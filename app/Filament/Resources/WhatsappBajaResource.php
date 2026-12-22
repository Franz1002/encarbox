<?php

namespace App\Filament\Resources;

use App\Filament\Pages\FichaCliente;
use App\Filament\Resources\WhatsappBajaResource\Pages;
use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Services\BajasWhatsapp;
use App\Services\WhatsApp\Conversaciones;
use App\Support\Telefono;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * WhatsApp → «No quieren avisos» (22 de diciembre, a pedido de Franz): quienes tocaron «No deseo avisos», con «Volver a
 * avisarle» para el que tiene otro paquete o lo tocó por error. La cuenta es de App\Services\BajasWhatsapp.
 */
class WhatsappBajaResource extends Resource
{
    protected static ?string $model = WhatsappBaja::class;

    protected static ?string $navigationIcon = 'heroicon-o-bell-slash';

    protected static ?string $navigationLabel = 'No quieren avisos';

    protected static ?string $navigationGroup = 'WhatsApp';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'cliente sin avisos';

    protected static ?string $pluralModelLabel = 'No quieren avisos';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'no-quieren-avisos';

    public static function canViewAny(): bool
    {
        return BajasWhatsapp::puede();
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
            // Primero los que tienen un paquete esperando: son los que no se enteraron
            ->defaultSort(function (Builder $query): Builder {
                $primero = BajasWhatsapp::conPaquete();

                return $query
                    ->when($primero !== [], fn (Builder $q) => $q->orderByRaw('CASE WHEN telefono IN (' . implode(',', array_fill(0, count($primero), '?')) . ') THEN 0 ELSE 1 END', $primero))
                    ->latest('id');
            })
            ->paginated([25, 50, 100])
            ->searchPlaceholder('Celular o nombre')
            ->columns([
                // En el celular, una tarjeta por cliente con el botón debajo: en una tabla quedaba escondido a la derecha
                Tables\Columns\Layout\Split::make([
                    Tables\Columns\TextColumn::make('telefono')
                        ->formatStateUsing(fn (string $state): string => Conversaciones::contacto($state)['nombre'] ?? 'Sin nombre')
                        ->description(fn (WhatsappBaja $record): string => Telefono::corto('+' . $record->telefono))
                        ->url(fn (WhatsappBaja $record): ?string => FichaCliente::urlDe($record->telefono))
                        ->wrap()
                        ->searchable(query: function (Builder $query, string $search): Builder {
                            $digitos = (string) preg_replace('/\D+/', '', $search);
                            $porNombre = Package::query()->where('destinatario_nombre', 'like', '%' . $search . '%')->limit(500)->pluck('destinatario_telefono')
                                ->map(fn (?string $t): ?string => Telefono::paraWhatsapp($t))->filter()->unique()->all();

                            return $query->where(fn (Builder $q) => $q->whereIn('telefono', $porNombre)
                                ->when($digitos !== '', fn (Builder $q) => $q->orWhere('telefono', 'like', '%' . $digitos . '%')));
                        }),

                    Tables\Columns\TextColumn::make('esperando')
                        ->state(fn (WhatsappBaja $record): array => BajasWhatsapp::esperando($record)->map(fn (Package $p): string => 'Espera ' . $p->codigo)->all())
                        ->badge()
                        ->color('warning')
                        ->placeholder('Nada esperando en la oficina'),

                    Tables\Columns\TextColumn::make('created_at')
                        ->formatStateUsing(fn (WhatsappBaja $record): string => 'Lo pidió ' . ErrorSistemaResource::cuando($record->created_at))
                        ->color('gray'),
                ])->from('md'),
            ])
            ->actions([static::accionVolver()])
            ->emptyStateHeading('Nadie pidió no recibir avisos')
            ->emptyStateDescription('Aquí salen los clientes que tocan «No deseo avisos» en el WhatsApp.');
    }

    private static function accionVolver(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('volver')
            ->label('Volver a avisarle')
            ->icon('heroicon-m-bell-alert')
            ->button()
            ->authorize(fn (): bool => BajasWhatsapp::puede())
            ->modalHeading('Volver a avisarle')
            ->modalDescription(fn (WhatsappBaja $record): string => 'Al ' . Telefono::corto('+' . $record->telefono) . ' le vuelven a llegar los avisos de sus paquetes. Si toca otra vez «No deseo avisos», vuelve a esta lista.')
            ->modalWidth('md')
            ->modalSubmitActionLabel('Volver a avisarle')
            ->form(function (WhatsappBaja $record): array {
                $sinAviso = BajasWhatsapp::sinAviso($record)->filter(fn (Package $p): bool => PackageResource::puedeAvisarOtraVez($p));

                return [
                    Forms\Components\ToggleButtons::make('motivo')
                        ->label('¿Por qué?')
                        ->options(BajasWhatsapp::MOTIVOS)
                        ->default(BajasWhatsapp::esperando($record)->isNotEmpty() ? 'otro_paquete' : 'por_error')
                        ->inline()
                        ->required()
                        // ToggleButtons no revisa solo que lo elegido sea una de sus opciones (docs/trampas.md)
                        ->in(array_keys(BajasWhatsapp::MOTIVOS)),
                    Forms\Components\Toggle::make('enviar')
                        ->label($sinAviso->count() === 1 ? 'Enviarle ahora el aviso con su código' : 'Enviarle ahora los avisos con sus códigos')
                        ->helperText($sinAviso->pluck('codigo')->implode(', ') . '. Cada aviso tiene costo.')
                        ->default(true)
                        ->visible($sinAviso->isNotEmpty()),
                ];
            })
            ->action(function (WhatsappBaja $record, array $data): void {
                // Antes de quitarlo: después ya no hay de quién buscar
                $avisar = ($data['enviar'] ?? false) ? BajasWhatsapp::sinAviso($record) : collect();

                if (! BajasWhatsapp::quitar($record, (string) $data['motivo'])) {
                    Notification::make()->title('Otra persona ya lo había quitado')->warning()->send();

                    return;
                }

                Notification::make()->title('Listo: le vuelven a llegar los avisos')->success()->send();

                // Dice de cada uno si salió y, si no, por qué
                $avisar->filter(fn (Package $p): bool => PackageResource::puedeAvisarOtraVez($p))
                    ->each(fn (Package $p) => PackageResource::enviarAvisoOtraVez($p));
            });
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListWhatsappBajas::route('/')];
    }
}
