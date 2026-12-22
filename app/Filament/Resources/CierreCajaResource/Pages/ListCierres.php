<?php

namespace App\Filament\Resources\CierreCajaResource\Pages;

use App\Filament\Resources\CierreCajaResource;
use App\Models\CierreCaja;
use App\Models\Movimiento;
use App\Services\CajaAhora;
use App\Services\Sucursales;
use App\Services\TicketTermico;
use Filament\Actions;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\UniqueConstraintViolationException;

class ListCierres extends ListRecords
{
    protected static string $resource = CierreCajaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // El cierre en un solo paso (V4, parte 4c, 21 de diciembre; Franz eligió 3A: «más sencillo, sin muchas trabas»):
            // el sistema dice cuánto efectivo tendría que haber, quien cierra escribe cuánto contó y listo. Lo del QR se
            // muestra para mirar. El fondo de mañana es lo que queda (lo contado menos lo que se saca al cerrar). Cada
            // sucursal cierra su caja (Sucursales::deLaCaja); mirando «Todas» con varias, se elige una arriba
            Actions\Action::make('cerrar_caja')
                ->label('Cerrar caja')
                ->icon('heroicon-o-lock-closed')
                ->disabled(fn() => Sucursales::deLaCaja() === null || !CierreCaja::hayPendientes())
                ->tooltip(fn() => match (true) {
                    Sucursales::deLaCaja() === null => 'Elige arriba la sucursal de la caja que vas a cerrar',
                    !CierreCaja::hayPendientes() => 'No hay movimientos nuevos desde el último cierre',
                    default => null,
                })
                ->modalWidth('2xl')
                ->modalHeading(fn () => 'Cierre de caja' . (Sucursales::hayVarias() ? ' de ' . Sucursales::nombreDe(Sucursales::deLaCaja()) : ''))
                ->modalSubmitActionLabel('Cerrar caja')
                // En el primer cierre, el fondo viene con el cambio que anotó un administrador en «Caja ahora»
                // (App\Services\CajaAhora): con fillForm no valen los ->default() de los campos
                ->fillForm(fn() => [
                    'hasta_id' => CierreCaja::ultimoMovimiento(),
                    'retiro' => 0,
                    'fondo_inicial' => CajaAhora::seAnotaElCambio() ? CajaAhora::cambioAnotado() : null,
                ])
                ->form([
                    Forms\Components\Hidden::make('hasta_id'),

                    Forms\Components\Placeholder::make('pendientes')
                        ->label('Por cerrar')
                        ->content(fn(Get $get) => CierreCaja::contarPendientes((int) $get('hasta_id')) . ' movimiento(s) desde el último cierre'),

                    Forms\Components\TextInput::make('fondo_inicial')
                        ->label('Fondo inicial de caja (Bs)')
                        ->helperText(fn() => CajaAhora::cambioAnotado() !== null
                            ? 'Es el dinero con el que empezó la caja (el cambio). Viene con lo que anotó un administrador: corrígelo si no es. Solo se pide la primera vez.'
                            : 'Es el dinero con el que empezó la caja (el cambio). Solo se pide la primera vez.')
                        ->numeric()
                        ->minValue(0)
                        ->default(0)
                        ->live(onBlur: true)
                        ->visible(fn() => CierreCaja::ultimo() === null),

                    // Cuánto tendría que haber, antes de contar: el fondo, lo cobrado en efectivo y las salidas
                    Forms\Components\Placeholder::make('deberia')
                        ->label('En la caja tendría que haber')
                        ->content(fn(Get $get) => CierreCaja::deberiaHtml(CierreCaja::calcularDesdeEstado($this->estado($get)))),

                    // Uno por uno, también lo que salió del QR (22 de diciembre: «que se note al cerrar caja»)
                    Forms\Components\Placeholder::make('salidas')
                        ->label('Gastos y retiros desde el último cierre')
                        ->visible(fn(Get $get) => CierreCaja::calcularDesdeEstado($this->estado($get))['lista_salidas'] !== [])
                        ->content(fn(Get $get) => CierreCaja::salidasHtml(CierreCaja::calcularDesdeEstado($this->estado($get)))),

                    Forms\Components\TextInput::make('contado')
                        ->label('¿Cuánto contaste? (Bs)')
                        ->helperText('Todo el efectivo que hay ahora en la caja, incluido el cambio.')
                        ->numeric()
                        ->minValue(0)
                        ->required()
                        ->live(onBlur: true),

                    Forms\Components\TextInput::make('retiro')
                        ->label('¿Sacas plata al cerrar? (Bs, opcional)')
                        ->helperText('Lo que entregas a un socio o depositas ahora. Lo demás queda como cambio para mañana.')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(fn(Get $get) => (float) ($get('contado') ?: 0))
                        ->default(0)
                        ->live(onBlur: true),

                    Forms\Components\Placeholder::make('cuadra')
                        ->label('¿Cuadra?')
                        ->visible(fn(Get $get) => filled($get('contado')))
                        ->content(fn(Get $get) => CierreCaja::cuadraHtml(CierreCaja::calcularDesdeEstado($this->estado($get)))),

                    Forms\Components\Textarea::make('nota')
                        ->label('Nota')
                        ->rows(2)
                        ->maxLength(255)
                        ->helperText('Obligatoria si sobra o falta plata: explica qué pasó. Si sacas plata, para quién es.')
                        ->required(fn(Get $get) => filled($get('contado')) && abs(CierreCaja::calcularDesdeEstado($this->estado($get))['diferencia']) > 0.004),
                ])
                ->action(fn(array $data) => $this->cerrar($data)),
        ];
    }

    /** Lo que el cajero escribió, listo para calcular. */
    private function estado(Get $get): array
    {
        return [
            'hasta_id' => $get('hasta_id'),
            'fondo_inicial' => $get('fondo_inicial'),
            'contado' => $get('contado'),
            'retiro' => $get('retiro'),
        ];
    }

    private function cerrar(array $data): void
    {
        // La caja se elige arriba: si cambió con la ventana abierta, o mira «Todas» con varias, no se cierra nada
        $sucursal = Sucursales::deLaCaja();

        if ($sucursal === null) {
            Notification::make()->title('Elige arriba la sucursal de la caja que vas a cerrar')->warning()->send();

            return;
        }

        $ultimo = CierreCaja::ultimo();
        $desdeId = (int) ($ultimo?->hasta_id ?? 0);
        $hastaId = (int) $data['hasta_id'];

        if ($hastaId <= $desdeId) {
            Notification::make()
                ->title('No hay movimientos nuevos para cerrar')
                ->warning()
                ->send();

            return;
        }

        $calculo = CierreCaja::calcularDesdeEstado($data);
        $nota = trim((string) ($data['nota'] ?? ''));

        if (abs($calculo['diferencia']) > 0.004 && mb_strlen($nota) < 3) {
            Notification::make()
                ->title('Hay una diferencia: anota la razón en la nota')
                ->danger()
                ->send();

            return;
        }

        try {
            $cierre = CierreCaja::create([
                'sucursal_id' => $sucursal,
                'desde_id' => $desdeId,
                'hasta_id' => $hastaId,
                'primer_fecha' => $calculo['primer_fecha'],
                'ultima_fecha' => $calculo['ultima_fecha'],
                'movimientos' => $calculo['movimientos'],
                'fondo_inicial' => $calculo['fondo_inicial'],
                'efectivo_cobrado' => $calculo['efectivo_cobrado'],
                'efectivo_esperado' => $calculo['efectivo_esperado'],
                'efectivo_contado' => $calculo['efectivo_contado'],
                'diferencia' => $calculo['diferencia'],
                'retiro' => $calculo['retiro'],
                'fondo_final' => $calculo['fondo_final'],
                'qr_esperado' => $calculo['qr_esperado'],
                'qr_verificado' => $calculo['qr_verificado'],
                'qr_diferencia' => $calculo['qr_diferencia'],
                'nota' => $nota !== '' ? $nota : null,
                'resumen' => ['por_tipo' => $calculo['por_tipo'], 'salidas' => $calculo['salidas']],
            ]);
        } catch (UniqueConstraintViolationException $e) {
            Notification::make()
                ->title('Otra persona acaba de cerrar la caja')
                ->body('Abre el cierre de nuevo para ver lo que queda por cerrar.')
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $diferencia = (float) $calculo['diferencia'];

        Notification::make()
            ->title('Caja cerrada')
            ->body(abs($diferencia) < 0.005
                ? 'La caja cuadra.'
                : ($diferencia > 0 ? 'Sobran ' : 'Faltan ') . 'Bs ' . number_format(abs($diferencia), 2) . '. Quedó anotado en el cierre.')
            ->color(abs($diferencia) < 0.005 ? 'success' : 'warning')
            ->persistent()
            ->send();

        $this->imprimirCierre($cierre);
    }

    /** El cierre ya quedó guardado: si falla la impresión, se reimprime desde la lista. */
    private function imprimirCierre(CierreCaja $cierre): void
    {
        if (!config('encarbox.imprimir_al_registrar')) {
            return;
        }

        try {
            TicketTermico::imprimirCierre($cierre);
        } catch (\Throwable $e) {
            report($e);

            Notification::make()
                ->title('La caja se cerró, pero no se pudo imprimir el comprobante')
                ->body('Usa "Imprimir" en la lista de cierres.')
                ->danger()
                ->persistent()
                ->send();
        }
    }
}