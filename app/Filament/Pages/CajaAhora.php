<?php

namespace App\Filament\Pages;

use App\Filament\Resources\CierreCajaResource;
use App\Filament\Resources\MovimientoResource;
use App\Services\CajaAhora as Caja;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * «Caja ahora» (2 de diciembre, a pedido de Franz: «una pestaña para ver un resumen corto del total de todo lo que
 * tendría que haber: efectivo, QR y el cambio»). En el menú, en Caja, arriba de «Cierre de caja». La cuenta es de
 * App\Services\CajaAhora: lo anotado en el libro desde el último cierre (antes del primero, desde el primer cobro).
 *
 * Lo que eligió Franz: en el menú; desde el último cierre, con lo de hoy debajo; y el cambio se anota aquí mismo hasta
 * el primer cierre. La ven administradores y caja (Permisos::CAJA_AHORA): primero la eligió solo para administradores y,
 * ese mismo día, al pedir que Inicio sea igual para todos, la abrió a caja. Anotar el cambio es de administradores
 * (Permisos::CAMBIAR_AJUSTES). Se pone al día sola cada minuto (wire:poll: no cuenta como uso de la sesión).
 */
class CajaAhora extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Caja';

    protected static ?string $navigationLabel = 'Caja ahora';

    // Arriba de «Cierre de caja», que va con 1
    protected static ?int $navigationSort = 0;

    protected static ?string $title = 'Caja ahora';

    protected static ?string $slug = 'caja-ahora';

    protected static string $view = 'filament.pages.caja-ahora';

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::CAJA_AHORA);
    }

    public function getSubheading(): ?string
    {
        return 'Lo que tendría que haber en este momento, según el libro de caja.';
    }

    protected function getHeaderActions(): array
    {
        return [
            // Solo antes del primer cierre (después, el cambio es lo que quedó en la caja en el último cierre) y solo
            // un administrador: caja mira la página, no anota el cambio
            Action::make('anotarCambio')
                ->label(fn (): string => Caja::cambioAnotado() === null ? 'Anotar el cambio' : 'Corregir el cambio')
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => static::puedeAnotarElCambio())
                ->modalHeading('El cambio de la caja')
                ->modalDescription('La plata que se deja en la caja para dar vuelto, sin contar lo cobrado. Vale hasta el primer cierre de caja, que lo trae ya escrito; después, el cambio es lo que quede en la caja en cada cierre.')
                ->modalWidth('md')
                ->modalSubmitActionLabel('Guardar')
                ->fillForm(fn (): array => ['monto' => Caja::cambioAnotado()])
                ->form([
                    TextInput::make('monto')
                        ->label('Cambio (Bs)')
                        ->numeric()
                        ->inputMode('decimal')
                        ->minValue(0)
                        ->maxValue(Caja::CAMBIO_MAXIMO)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    // La página pudo quedar abierta desde antes de que le cambien el rol
                    abort_unless(Permisos::puede(Permisos::CAMBIAR_AJUSTES), 403);

                    if (! Caja::anotarCambio((float) $data['monto'])) {
                        Notification::make()
                            ->title('Ya hay un cierre de caja')
                            ->body('Desde el primer cierre, el cambio es lo que quedó en la caja en el último cierre: ya no se anota a mano.')
                            ->warning()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Cambio anotado: ' . Caja::bs((float) Caja::cambioAnotado()))
                        ->success()
                        ->send();
                }),
        ];
    }

    /** Un administrador, y solo mientras no haya un cierre de caja. */
    private static function puedeAnotarElCambio(): bool
    {
        return Permisos::puede(Permisos::CAMBIAR_AJUSTES) && Caja::seAnotaElCambio();
    }

    protected function getViewData(): array
    {
        // También en cada actualización sola de la página, no solo al abrirla
        abort_unless(static::canAccess(), 403);

        return [
            'caja' => Caja::ahora(),
            'puedeAnotar' => static::puedeAnotarElCambio(),
            'actualizado' => now()->format('H:i'),
            'cierre' => CierreCajaResource::getUrl(),
            'libro' => MovimientoResource::getUrl(),
        ];
    }
}
