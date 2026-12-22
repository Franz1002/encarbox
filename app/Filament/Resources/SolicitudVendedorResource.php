<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SolicitudVendedorResource\Pages;
use App\Models\SolicitudVendedor;
use App\Services\EnlaceVendedor;
use App\Services\SolicitudesVendedor;
use App\Support\Permisos;
use App\Support\Telefono;
use Filament\Forms;
use Filament\Notifications\Actions\Action as AccionAviso;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Vendedores → Solicitudes (27 de noviembre, a pedido de Franz): quienes pidieron ser vendedor desde el sitio
 * (App\Services\SolicitudesVendedor). Se les escribe por WhatsApp para verificarlos, se mira su página y se aprueban
 * (se crea el vendedor, con su enlace) o se rechazan. Para quienes registran (administradores y caja).
 */
class SolicitudVendedorResource extends Resource
{
    protected static ?string $model = SolicitudVendedor::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-plus';

    protected static ?string $navigationLabel = 'Solicitudes';

    protected static ?string $navigationParentItem = 'Vendedores';

    protected static ?string $modelLabel = 'solicitud';

    protected static ?string $pluralModelLabel = 'solicitudes de vendedores';

    protected static ?string $slug = 'vendedores/solicitudes';

    public static function canViewAny(): bool
    {
        return Permisos::puede(Permisos::REGISTRAR);
    }

    /** En el menú, debajo de Vendedores, desde que llegó la primera. */
    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny() && SolicitudVendedor::query()->exists();
    }

    public static function getNavigationBadge(): ?string
    {
        $pendientes = SolicitudesVendedor::pendientes();

        return $pendientes > 0 ? (string) $pendientes : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Solicitudes sin revisar';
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
        $pendiente = fn (SolicitudVendedor $record): bool => in_array($record->estado, SolicitudesVendedor::SIN_REVISAR, true);

        return $table
            // Las que faltan revisar primero, después las que esperan una sucursal, y dentro, las más nuevas
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['revisadaPor:id,name', 'vendedor:id,nombre', 'sucursal:id,nombre,activa'])
                ->orderByRaw("CASE WHEN estado = 'pendiente' THEN 0 WHEN estado = 'en_espera' THEN 1 ELSE 2 END")
                ->orderByDesc('created_at'))
            ->columns([
                Tables\Columns\TextColumn::make('tienda')
                    ->label('Tienda')
                    ->description(fn (SolicitudVendedor $record): string => $record->nombre . ' · ' . Telefono::corto($record->telefono))
                    ->weight(FontWeight::Medium)
                    ->wrap()
                    ->searchable(['tienda', 'nombre', 'telefono']),

                Tables\Columns\TextColumn::make('que_vende')
                    ->label('Qué vende')
                    ->placeholder('No se le preguntó')
                    ->description(fn (SolicitudVendedor $record): ?string => $record->zona)
                    ->wrap()
                    ->visibleFrom('md'),

                // Su página en redes: solo de Facebook, Instagram o TikTok (SolicitudesVendedor::redSocial)
                Tables\Columns\TextColumn::make('red_social')
                    ->label('Su página')
                    ->formatStateUsing(fn (?string $state): string => $state ? (string) parse_url($state, PHP_URL_HOST) : '—')
                    ->url(fn (SolicitudVendedor $record): ?string => $record->red_social, shouldOpenInNewTab: true)
                    ->color('primary')
                    ->placeholder('No puso')
                    ->visibleFrom('md'),

                Tables\Columns\TextColumn::make('estado')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (string $state, SolicitudVendedor $record): string => match ($state) {
                        'en_espera' => $record->sucursal?->activa ? 'Avísale: ya abrió ' . $record->sucursal->nombre : 'Espera ' . ($record->sucursal?->nombre ?? 'una sucursal'),
                        'aprobada' => 'Aprobada',
                        'rechazada' => 'Rechazada',
                        default => 'Por revisar',
                    })
                    ->color(fn (string $state, SolicitudVendedor $record): string => match ($state) {
                        'en_espera' => $record->sucursal?->activa ? 'warning' : 'info',
                        'aprobada' => 'success',
                        'rechazada' => 'gray',
                        default => 'warning',
                    })
                    ->description(fn (SolicitudVendedor $record): string => $pendiente($record)
                        ? 'Llegó el ' . EnlaceVendedor::fecha($record->created_at) . ' a las ' . $record->created_at->format('H:i')
                        : trim(($record->revisadaPor?->name ?? '') . ' · ' . ($record->revisada_at ? EnlaceVendedor::fecha($record->revisada_at) : ''), ' ·')
                            . ($record->motivo ? ' · ' . $record->motivo : '')),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('estado')
                    ->label('Estado')
                    ->options([
                        'pendiente' => 'Por revisar',
                        'en_espera' => 'Esperan una sucursal',
                        'aprobada' => 'Aprobadas',
                        'rechazada' => 'Rechazadas',
                    ]),
            ])
            ->actions([
                // Verificarlo: el WhatsApp de la oficina con el mensaje ya escrito (gratis)
                Tables\Actions\Action::make('escribirle')
                    ->label('Escribirle')
                    ->icon('heroicon-m-chat-bubble-left-right')
                    ->color('success')
                    ->visible($pendiente)
                    ->url(fn (SolicitudVendedor $record): ?string => SolicitudesVendedor::enlaceWhatsapp($record), shouldOpenInNewTab: true)
                    ->extraAttributes(['class' => 'eb-accion-corta']),

                Tables\Actions\Action::make('aprobar')
                    ->label('Aprobar')
                    ->icon('heroicon-m-check')
                    ->color('primary')
                    ->visible($pendiente)
                    ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
                    ->requiresConfirmation()
                    ->modalIcon('heroicon-o-building-storefront')
                    ->modalHeading(fn (SolicitudVendedor $record): string => 'Aprobar a ' . $record->tienda)
                    ->modalDescription(fn (SolicitudVendedor $record): string => $record->nombre . ', al ' . Telefono::corto($record->telefono)
                        . '. Antes, verifícalo: escríbele o llámalo a ese celular y mira su página. Al aprobar se crea su enlace, para enviárselo desde Vendedores.')
                    ->modalSubmitActionLabel('Aprobar')
                    ->action(function (SolicitudVendedor $record): void {
                        $vendedor = SolicitudesVendedor::aprobar($record, auth()->user());

                        if ($vendedor === null) {
                            Notification::make()->title('Esa solicitud ya estaba revisada')->warning()->send();

                            return;
                        }

                        Notification::make()
                            ->title('Solicitud aprobada')
                            ->body($vendedor->nombre . ' ya es vendedor. Envíale su enlace desde Vendedores.')
                            ->success()
                            ->actions([
                                AccionAviso::make('enviar')
                                    ->label('Ir a enviarle su enlace')
                                    ->button()
                                    ->url(VendedorResource::getUrl('index', ['tableSearch' => Telefono::corto($vendedor->telefono)])),
                            ])
                            ->persistent()
                            ->send();
                    })
                    ->extraAttributes(['class' => 'eb-accion-corta']),

                Tables\Actions\Action::make('rechazar')
                    ->label('Rechazar')
                    ->icon('heroicon-m-x-mark')
                    ->color('danger')
                    ->visible($pendiente)
                    ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
                    ->modalHeading(fn (SolicitudVendedor $record): string => 'Rechazar a ' . $record->tienda)
                    ->modalDescription('No se le avisa nada: si hace falta, escríbele. Las rechazadas se borran solas a los ' . SolicitudesVendedor::DIAS_RECHAZADAS . ' días.')
                    ->form([
                        Forms\Components\TextInput::make('motivo')
                            ->label('Por qué (opcional, solo para el personal)')
                            ->maxLength(255)
                            ->validationMessages(['max' => 'Puede tener hasta 255 letras.']),
                    ])
                    ->modalSubmitActionLabel('Rechazar')
                    ->action(function (SolicitudVendedor $record, array $data): void {
                        if (! SolicitudesVendedor::rechazar($record, auth()->user(), $data['motivo'] ?? null)) {
                            Notification::make()->title('Esa solicitud ya estaba revisada')->warning()->send();

                            return;
                        }

                        Notification::make()->title('Solicitud rechazada')->success()->send();
                    })
                    ->extraAttributes(['class' => 'eb-accion-corta']),
            ])
            ->recordUrl(null)
            ->paginated([25, 50])
            ->searchPlaceholder('Tienda, nombre o celular…')
            ->emptyStateHeading('No hay solicitudes')
            ->emptyStateDescription('Llegan del sitio: de «Quiero ser vendedor» y de «Quillacollo, muy pronto».')
            ->emptyStateIcon('heroicon-o-user-plus');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSolicitudesVendedor::route('/'),
        ];
    }
}
