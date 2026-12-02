<?php

namespace App\Filament\Resources\CierreCajaResource\Pages;

use App\Filament\Resources\CierreCajaResource;
use App\Models\CierreCaja;
use App\Models\Movimiento;
use App\Services\CajaAhora;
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
            Actions\Action::make('cerrar_caja')
                ->label('Cerrar caja')
                ->icon('heroicon-o-lock-closed')
                ->disabled(fn() => !CierreCaja::hayPendientes())
                ->tooltip(fn() => CierreCaja::hayPendientes() ? null : 'No hay movimientos nuevos desde el último cierre')
                ->modalWidth('3xl')
                ->modalHeading('Cierre de caja')
                ->modalSubmitActionLabel('Confirmar y cerrar caja')
                // En el primer cierre, el fondo viene con el cambio que anotó un administrador en «Caja ahora»
                // (App\Services\CajaAhora): con fillForm no valen los ->default() de los campos
                ->fillForm(fn() => [
                    'hasta_id' => (int) Movimiento::max('id'),
                    'retiro' => 0,
                    'fondo_inicial' => CajaAhora::seAnotaElCambio() ? CajaAhora::cambioAnotado() : null,
                ])
                ->steps([
                    Forms\Components\Wizard\Step::make('Conteo')
                        ->description('Cuenta el dinero y anota lo que hay')
                        ->schema([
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
                                ->visible(fn() => CierreCaja::ultimo() === null),

                            Forms\Components\TextInput::make('contado')
                                ->label('Efectivo contado en caja (Bs)')
                                ->helperText('Cuenta TODO el efectivo que hay ahora, incluido el cambio. Aquí aún no verás cuánto debería haber.')
                                ->numeric()
                                ->minValue(0)
                                ->required()
                                ->live(onBlur: true),

                            Forms\Components\TextInput::make('retiro')
                                ->label('Efectivo que retiras de la caja (Bs)')
                                ->helperText('Lo que entregas a un socio o depositas. El resto queda como cambio para el siguiente turno.')
                                ->numeric()
                                ->minValue(0)
                                ->maxValue(fn(Get $get) => (float) ($get('contado') ?: 0))
                                ->required()
                                ->live(onBlur: true),

                            Forms\Components\TextInput::make('qr_verificado')
                                ->label('Total cobrado por QR según tu app o banco (Bs), opcional')
                                ->numeric()
                                ->minValue(0)
                                ->live(onBlur: true),
                        ]),

                    Forms\Components\Wizard\Step::make('Revisión')
                        ->description('Compara con lo que dice el libro de caja')
                        ->schema([
                            Forms\Components\Placeholder::make('resumen')
                                ->hiddenLabel()
                                ->content(fn(Get $get) => CierreCaja::resumenHtml(
                                    CierreCaja::calcularDesdeEstado($this->estado($get))
                                )),

                            Forms\Components\Textarea::make('nota')
                                ->label('Nota')
                                ->rows(2)
                                ->maxLength(255)
                                ->helperText('Obligatoria si hay sobrante o faltante. Explica qué pasó, o a quién entregas el retiro.')
                                ->required(fn(Get $get) => abs(CierreCaja::calcularDesdeEstado($this->estado($get))['diferencia']) > 0.004),
                        ]),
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
            'qr_verificado' => $get('qr_verificado'),
        ];
    }

    private function cerrar(array $data): void
    {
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
                'resumen' => ['por_tipo' => $calculo['por_tipo']],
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