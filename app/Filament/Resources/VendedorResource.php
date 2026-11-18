<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VendedorResource\Pages;
use App\Models\Bitacora;
use App\Models\Vendedor;
use App\Services\EnlaceVendedor;
use App\Support\Permisos;
use App\Support\Telefono;
use Filament\Actions\StaticAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\MaxWidth;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Vendedores (parte 5 del plan; lo aprobó Franz el 18 de noviembre): cada remitente, reconocido por su celular,
 * con cuántos paquetes dejó y su enlace privado (App\Services\EnlaceVendedor). El enlace se envía a mano desde el
 * WhatsApp de la oficina (gratis), con el mensaje ya escrito. Lo ven quienes registran (administradores y caja);
 * cambiar el enlace es del administrador. Los vendedores se anotan solos al registrar sus paquetes.
 */
class VendedorResource extends Resource
{
    protected static ?string $model = Vendedor::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = 'Vendedores';

    protected static ?string $modelLabel = 'vendedor';

    protected static ?string $pluralModelLabel = 'vendedores';

    protected static ?string $slug = 'vendedores';

    public static function canViewAny(): bool
    {
        return Permisos::puede(Permisos::REGISTRAR);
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
        $desde = now()->subDays(EnlaceVendedor::DIAS)->startOfDay();
        $paquetes = fn (?int $cantidad): string => (int) $cantidad === 1 ? '1 paquete' : (int) $cantidad . ' paquetes';

        return $table
            // Lo que se cuenta de sus paquetes, en la misma consulta
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with('enviadoPor:id,name')
                ->withCount([
                    'paquetes as recientes' => fn (Builder $q) => $q->where('created_at', '>=', $desde),
                    'paquetes as en_oficina' => fn (Builder $q) => $q->where('estado', 'pendiente')->where('domicilio', false),
                ])
                ->withMax('paquetes as ultimo_paquete', 'created_at'))
            ->defaultSort('ultimo_paquete', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                Tables\Columns\TextColumn::make('nombre')
                    ->label('Vendedor')
                    ->description(fn (Vendedor $record): string => Telefono::corto($record->telefono))
                    ->weight(FontWeight::Medium)
                    ->wrap()
                    ->searchable(['nombre', 'telefono']),

                Tables\Columns\TextColumn::make('recientes')
                    ->label('Últimos ' . EnlaceVendedor::DIAS . ' días')
                    ->formatStateUsing(fn ($state): string => $paquetes($state))
                    ->sortable()
                    ->visibleFrom('md'),

                Tables\Columns\TextColumn::make('en_oficina')
                    ->label('En la oficina')
                    ->formatStateUsing(fn ($state): string => (int) $state > 0 ? $paquetes($state) : '—')
                    ->sortable()
                    ->visibleFrom('md'),

                Tables\Columns\TextColumn::make('ultimo_paquete')
                    ->label('Último paquete')
                    ->formatStateUsing(fn ($state): string => $state ? EnlaceVendedor::fecha(Carbon::parse($state)) : '—')
                    ->sortable()
                    ->visibleFrom('lg'),

                // Si ya tiene su enlace: el personal sabe a quién falta enviárselo
                Tables\Columns\TextColumn::make('enlace_enviado_at')
                    ->label('Su enlace')
                    ->state(fn (Vendedor $record): string => EnlaceVendedor::enviado($record) ?? 'Todavía no se le envió')
                    ->color(fn (Vendedor $record): string => $record->enlace_enviado_at !== null ? 'gray' : 'warning')
                    ->icon(fn (Vendedor $record): ?string => $record->enlace_enviado_at !== null ? 'heroicon-m-check' : null)
                    ->wrap()
                    ->sortable()
                    ->visibleFrom('md'),
            ])
            ->actions([
                static::accionEnviarEnlace(),

                Tables\Actions\ActionGroup::make([
                    // Lo mismo que ve el vendedor. Con la sesión del panel abierta no va al registro de accesos
                    Tables\Actions\Action::make('ver_pagina')
                        ->label('Ver su página')
                        ->icon('heroicon-m-arrow-top-right-on-square')
                        ->url(fn (Vendedor $record): string => $record->url(), shouldOpenInNewTab: true),

                    // Si el enlace llegó a quien no debía: el de ahora deja de funcionar
                    Tables\Actions\Action::make('cambiar_enlace')
                        ->label('Cambiar enlace')
                        ->icon('heroicon-m-arrow-path')
                        ->color('danger')
                        ->visible(fn (): bool => Permisos::esAdmin())
                        ->authorize(fn (): bool => Permisos::esAdmin())
                        ->requiresConfirmation()
                        ->modalHeading(fn (Vendedor $record): string => 'Cambiar el enlace de ' . $record->nombre)
                        ->modalDescription('El enlace de ahora deja de funcionar, también el QR de los comprobantes que ya se imprimieron. Después envíale el nuevo con «Enviar enlace».')
                        ->modalSubmitActionLabel('Cambiar enlace')
                        ->action(function (Vendedor $record): void {
                            $record->cambiarEnlace();

                            Bitacora::anotar('vendedores', 'Cambió el enlace de ' . $record->nombre, $record, [
                                Bitacora::dato('Celular', Telefono::corto($record->telefono)),
                            ]);

                            Notification::make()
                                ->title('Enlace cambiado')
                                ->body('El de antes ya no funciona. Envíale el nuevo con «Enviar enlace».')
                                ->success()
                                ->send();
                        }),
                ])
                    ->label('Más acciones')
                    ->tooltip('Más acciones')
                    ->color('gray'),
            ])
            ->recordUrl(null)
            ->searchPlaceholder('Nombre o celular…')
            ->emptyStateHeading('Todavía no hay vendedores')
            ->emptyStateDescription('Se anotan solos al registrar sus paquetes.')
            ->emptyStateIcon('heroicon-o-building-storefront');
    }

    /**
     * "Enviar enlace": una ventana con el mensaje tal cual le llega, "Enviar por WhatsApp" (abre el WhatsApp de la
     * oficina con el mensaje ya escrito: gratis, porque no es una plantilla) y "Ya se lo envié", que anota quién y
     * cuándo. Como "Escribirle" en Paquetes.
     */
    protected static function accionEnviarEnlace(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('enviar_enlace')
            ->label(fn (Vendedor $record): string => $record->enlace_enviado_at !== null ? 'Enviar otra vez' : 'Enviar enlace')
            ->icon('heroicon-m-chat-bubble-left-right')
            ->color(fn (Vendedor $record): string => $record->enlace_enviado_at !== null ? 'gray' : 'success')
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            ->modalHeading('Enviarle su enlace')
            ->modalDescription(fn (Vendedor $record): string => 'Para ' . $record->nombre . ', al ' . Telefono::corto($record->telefono) . '.')
            ->modalContent(fn (Vendedor $record) => view('filament.vendedores.enviar-enlace', [
                'mensaje' => EnlaceVendedor::mensaje($record),
                'enviado' => EnlaceVendedor::enviado($record, conHora: true),
                'sinWhatsapp' => EnlaceVendedor::enlaceWhatsapp($record) === null,
            ]))
            ->modalWidth(MaxWidth::ExtraLarge)
            ->modalSubmitActionLabel('Ya se lo envié')
            ->modalSubmitAction(fn (StaticAction $action): StaticAction => $action->color('primary'))
            // Primero WhatsApp y después "Ya se lo envié", en el orden en que se usan
            ->modalFooterActions(fn (Tables\Actions\Action $action, Vendedor $record): array => array_values(array_filter([
                ($enlace = EnlaceVendedor::enlaceWhatsapp($record)) !== null
                    ? $action->makeModalAction('whatsapp')
                        ->label('Enviar por WhatsApp')
                        ->icon('heroicon-m-chat-bubble-left-right')
                        ->color('success')
                        ->url($enlace, shouldOpenInNewTab: true)
                    : null,
                $action->getModalSubmitAction(),
                $action->getModalCancelAction(),
            ])))
            ->action(function (Vendedor $record): void {
                EnlaceVendedor::anotarEnvio($record, auth()->user());

                Notification::make()
                    ->title('Anotado: le enviaste su enlace a ' . $record->nombre)
                    ->success()
                    ->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVendedores::route('/'),
        ];
    }
}
