<?php

namespace App\Filament\Pages;

use App\Filament\Resources\CierreCajaResource;
use App\Filament\Resources\MovimientoResource;
use App\Services\CajaAhora as Caja;
use App\Support\Permisos;
use Filament\Actions\Action;
use App\Models\Movimiento;
use App\Services\SalidasCaja;
use App\Services\Sucursales;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Get;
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

    protected static ?string $navigationLabel = 'Caja ahora';
    protected static ?string $navigationGroup = 'Caja';

    protected static ?int $navigationSort = 0;

    // Arriba de «Cierre de caja», que va con 1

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
            // Un gasto o un retiro, en el momento en que sale la plata (V4, parte 4c; lo pidió el contador y Franz eligió
            // 1A y 2A): administradores y caja, en la caja que están mirando (App\Services\SalidasCaja)
            Action::make('anotarSalida')
                ->label('Anotar salida')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->visible(fn (): bool => Permisos::puede(Permisos::SALIDAS) && Sucursales::deLaCaja() !== null)
                ->modalHeading(fn (): string => 'Salida de la caja' . (Sucursales::hayVarias() ? ' de ' . Sucursales::nombreDe(Sucursales::deLaCaja()) : ''))
                ->modalDescription('Un gasto o la plata que sacas de la caja. Queda en el libro de caja y se resta de lo que tendría que haber. No se borra: si te equivocas, un administrador la corrige en el Libro de caja.')
                ->modalWidth('lg')
                ->modalSubmitActionLabel('Anotar')
                ->form([
                    ToggleButtons::make('tipo')
                        ->label('¿Qué es?')
                        ->options(['gasto' => 'Un gasto', 'retiro' => 'Un retiro'])
                        ->default('gasto')
                        ->inline()
                        ->required()
                        // ToggleButtons no revisa solo que lo elegido sea una de sus opciones (docs/trampas.md)
                        ->in(['gasto', 'retiro'])
                        ->validationMessages(['in' => 'Elige una de las opciones.'])
                        ->live(),
                    Select::make('categoria')
                        ->label('Categoría')
                        ->options(Movimiento::CATEGORIAS)
                        ->native(true)
                        ->required(fn (Get $get): bool => $get('tipo') === 'gasto')
                        ->in(array_keys(Movimiento::CATEGORIAS))
                        ->visible(fn (Get $get): bool => $get('tipo') === 'gasto'),
                    TextInput::make('monto')
                        ->label('Monto (Bs)')
                        ->numeric()
                        ->inputMode('decimal')
                        ->minValue(0.01)
                        ->maxValue(SalidasCaja::MAXIMO)
                        ->required(),
                    ToggleButtons::make('de_donde')
                        ->label('¿De dónde sale?')
                        ->options(SalidasCaja::DE_DONDE)
                        ->default('efectivo')
                        ->inline()
                        ->required()
                        ->in(array_keys(SalidasCaja::DE_DONDE))
                        ->validationMessages(['in' => 'Elige una de las opciones.'])
                        ->helperText('Solo lo que sale en efectivo se resta de lo que tendría que haber en la caja.'),
                    TextInput::make('descripcion')
                        ->label(fn (Get $get): string => $get('tipo') === 'retiro' ? '¿Para quién o para qué?' : '¿En qué se gastó?')
                        ->placeholder(fn (Get $get): string => $get('tipo') === 'retiro' ? 'Por ejemplo, «Se lo llevó Franz para depositar»' : 'Por ejemplo, «Cinta de embalar»')
                        ->required()
                        ->minLength(3)
                        ->maxLength(SalidasCaja::LARGO),
                    FileUpload::make('comprobante')
                        ->label('Foto del recibo (opcional)')
                        ->disk('local')
                        ->directory(SalidasCaja::CARPETA)
                        ->visibility('private')
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'application/pdf'])
                        ->maxSize(8192),
                ])
                ->action(function (array $data, Action $action): void {
                    try {
                        SalidasCaja::anotar(
                            (string) $data['tipo'],
                            (float) str_replace(',', '.', (string) $data['monto']),
                            (string) $data['de_donde'],
                            (string) $data['descripcion'],
                            $data['categoria'] ?? null,
                            filled($data['comprobante'] ?? null) ? (string) $data['comprobante'] : null,
                        );
                    } catch (\InvalidArgumentException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                        $action->halt();
                    }

                    Notification::make()
                        ->title(($data['tipo'] === 'gasto' ? 'Gasto anotado: ' : 'Retiro anotado: ') . Caja::bs((float) str_replace(',', '.', (string) $data['monto'])))
                        ->success()
                        ->send();
                }),

            // Solo antes del primer cierre (después, el cambio es lo que quedó en la caja en el último cierre) y solo
            // un administrador: caja mira la página, no anota el cambio
            Action::make('anotarCambio')
                ->label(fn (): string => Caja::cambioAnotado() === null ? 'Anotar el cambio' : 'Corregir el cambio')
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => static::puedeAnotarElCambio() && Sucursales::deLaCaja() !== null)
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
                    // La página pudo quedar abierta desde antes de que le cambien el rol; y mirando «Todas» con varias
                    // sucursales no hay caja elegida: el cambio iría a la de la principal sin querer
                    abort_unless(Permisos::puede(Permisos::CAMBIAR_AJUSTES) && Sucursales::deLaCaja() !== null, 403);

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

        // Mirando «Todas», con más de una sucursal: no se suma la plata de dos oficinas; se pide elegir una (V4, 4c)
        $sucursal = Sucursales::deLaCaja();

        return [
            'caja' => $sucursal !== null ? Caja::ahora() : null,
            'sucursal' => Sucursales::hayVarias() && $sucursal !== null ? Sucursales::nombreDe($sucursal) : null,
            'puedeAnotar' => static::puedeAnotarElCambio(),
            'actualizado' => now()->format('H:i'),
            'cierre' => CierreCajaResource::getUrl(),
            'libro' => MovimientoResource::getUrl(),
        ];
    }
}
