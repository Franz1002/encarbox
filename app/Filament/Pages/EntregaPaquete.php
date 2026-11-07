<?php

namespace App\Filament\Pages;

use App\Models\Package;
use App\Models\Movimiento;
use App\Models\User;
use App\Services\TicketTermico;
use App\Support\Telefono;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;

class EntregaPaquete extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-truck';
    protected static ?string $navigationLabel = 'Entregar paquete';
    protected static ?string $title = 'Entregar paquete';

    protected static string $view = 'filament.pages.entrega-paquete';

    public string $busqueda = 'ENB-';
    public ?Package $paquete = null;
    public string $telefonoVerificacion = '';
    public bool $ocultarSugerencias = false;

    // Quién retira
    public string $quienRetira = 'destinatario'; // destinatario | otro
    public string $retiraNombre = '';
    public string $retiraCi = '';

    // Cobro en la entrega (recargo y domicilio)
    public string $metodoCobro = 'efectivo';     // efectivo | qr
    public bool $cobroConfirmado = false;
    public bool $editarRecargo = false;
    public string $recargoMonto = '';
    public string $recargoMotivo = '';
    public string $domicilioRepartidorId = '';
    public string $domicilioMonto = '';

    public function mount(): void
    {
        $this->busqueda = 'ENB-';
    }

    public function updatedBusqueda(): void
    {
        $valor = strtoupper(trim($this->busqueda));

        // Si se escanea el adhesivo (REF-0457) se deja tal cual; si no, se asegura el prefijo ENB-
        if ($valor !== '' && !str_contains($valor, 'REF') && !str_starts_with($valor, 'ENB-')) {
            $valor = 'ENB-' . $valor;
        }

        $this->busqueda = $valor;
        $this->paquete = null;
        $this->ocultarSugerencias = false;
    }

    // Si cambia un monto, hay que volver a confirmar el cobro
    public function updatedRecargoMonto(): void
    {
        $this->cobroConfirmado = false;
    }

    public function updatedDomicilioMonto(): void
    {
        $this->cobroConfirmado = false;
    }

    public function getSugerenciasProperty()
    {
        if ($this->ocultarSugerencias || strlen($this->busqueda) <= 4 || str_contains($this->busqueda, 'REF')) {
            return collect();
        }

        return Package::where('estado', 'pendiente')
            ->where('codigo', 'like', strtoupper($this->busqueda) . '%')
            ->limit(5)
            ->get();
    }

    /** Usuarios activos que pueden llevar un paquete a domicilio. */
    public function getRepartidoresProperty()
    {
        return User::where('activo', true)->orderBy('name')->pluck('name', 'id');
    }

    /**
     * Montos del cobro en la entrega: recargo (calculado o editado) y domicilio.
     */
    public function getCobroProperty(): array
    {
        if (!$this->paquete) {
            return ['calculado' => 0.0, 'recargo' => 0.0, 'domicilio' => 0.0, 'total' => 0.0];
        }

        $calculado = $this->paquete->recargoPendiente();
        $recargo = $this->editarRecargo ? $this->numero($this->recargoMonto) : $calculado;
        $domicilio = $this->paquete->domicilio ? $this->numero($this->domicilioMonto) : 0.0;

        return [
            'calculado' => $calculado,
            'recargo' => $recargo,
            'domicilio' => $domicilio,
            'total' => round($recargo + $domicilio, 2),
        ];
    }

    public function seleccionar(int $packageId): void
    {
        $this->paquete = Package::find($packageId);

        if ($this->paquete) {
            $this->busqueda = $this->paquete->codigo;
        }

        $this->limpiarFormulario();
        $this->ocultarSugerencias = true;
    }

    public function buscar(): void
    {
        $valor = strtoupper(trim($this->busqueda));

        if (preg_match('/REF-(\d+)/', $valor, $coincidencia)) {
            // Adhesivo del paquete
            $this->paquete = Package::find((int) $coincidencia[1]);
        } else {
            $this->paquete = Package::where('codigo', $valor)->first();
        }

        if (!$this->paquete) {
            Notification::make()
                ->title('No se encontró ningún paquete con ese código')
                ->danger()
                ->send();
        }

        $this->limpiarFormulario();
        $this->ocultarSugerencias = true;
    }

    public function activarEdicionRecargo(): void
    {
        if (!$this->paquete) {
            return;
        }

        $this->editarRecargo = true;
        $this->recargoMonto = number_format($this->paquete->recargoPendiente(), 2, '.', '');
        $this->recargoMotivo = '';
        $this->cobroConfirmado = false;
    }

    public function cancelarEdicionRecargo(): void
    {
        $this->editarRecargo = false;
        $this->recargoMonto = '';
        $this->recargoMotivo = '';
        $this->cobroConfirmado = false;
    }

    public function confirmarEntrega(): void
    {
        if (!$this->paquete) {
            return;
        }

        // Se vuelve a leer de la base para no confiar en datos viejos de la pantalla
        $paquete = Package::find($this->paquete->id);

        if (!$paquete || $paquete->estado === 'entregado') {
            Notification::make()
                ->title('Este paquete ya fue entregado anteriormente')
                ->warning()
                ->send();

            return;
        }

        // 1. Celular del destinatario
        $ingresado = Telefono::normalizar($this->telefonoVerificacion);
        $guardado = Telefono::normalizar($paquete->destinatario_telefono);

        if ($ingresado === null || $ingresado !== $guardado) {
            $this->error('El celular no coincide con el registrado. Verifica antes de entregar.');

            return;
        }

        // 2. Quién retira
        $retiraOtro = $this->quienRetira === 'otro';

        if ($retiraOtro && (trim($this->retiraNombre) === '' || trim($this->retiraCi) === '')) {
            $this->error('Si retira otra persona, anota su nombre y su carnet');

            return;
        }

        // 3. Recargo por almacenaje (calculado, o editado con motivo)
        $calculado = $paquete->recargoPendiente();
        $recargo = $calculado;

        if ($this->editarRecargo) {
            if (!is_numeric(str_replace(',', '.', trim($this->recargoMonto)))) {
                $this->error('Escribe un monto válido para el recargo');

                return;
            }

            $recargo = $this->numero($this->recargoMonto);
        }

        $montoModificado = abs($recargo - $calculado) > 0.001;

        if ($montoModificado && mb_strlen(trim($this->recargoMotivo)) < 3) {
            $this->error('Anota el motivo del cambio de monto del recargo');

            return;
        }

        // 4. Domicilio: el repartidor es un usuario activo del sistema
        $domicilio = 0.0;
        $repartidor = null;

        if ($paquete->domicilio) {
            $repartidor = User::where('activo', true)->find((int) $this->domicilioRepartidorId);

            if (!$repartidor) {
                $this->error('Elige quién lleva el paquete a domicilio');

                return;
            }

            $monto = str_replace(',', '.', trim($this->domicilioMonto));

            if ($monto !== '' && !is_numeric($monto)) {
                $this->error('Escribe un monto válido para el domicilio');

                return;
            }

            $domicilio = $this->numero($this->domicilioMonto);
        }

        // 5. Cobro confirmado
        $total = round($recargo + $domicilio, 2);

        if ($total > 0 && !$this->cobroConfirmado) {
            $this->error('Cobra Bs ' . number_format($total, 2) . ' y márcalo antes de entregar');

            return;
        }

        $dias = $paquete->diasAlmacenaje();

        $entregado = DB::transaction(function () use ($paquete, $retiraOtro, $calculado, $recargo, $montoModificado, $domicilio, $repartidor, $total, $dias) {
            $fresco = Package::lockForUpdate()->find($paquete->id);

            if ($fresco->estado === 'entregado') {
                return false;
            }

            $datos = [
                'estado' => 'entregado',
                'entregado_por' => auth()->id(),
                'fecha_entrega' => now(),
                'retirado_por' => $retiraOtro ? trim($this->retiraNombre) : $fresco->destinatario_nombre,
                'retirado_por_ci' => $retiraOtro ? trim($this->retiraCi) : $fresco->destinatario_ci,
                'dias_almacenaje' => $dias,
                'recargo_calculado' => $calculado,
                'recargo_cobrado' => $recargo,
                'recargo_motivo' => $montoModificado ? trim($this->recargoMotivo) : null,
                'metodo_pago_entrega' => $total > 0 ? $this->metodoCobro : null,
            ];

            if ($fresco->domicilio && $repartidor) {
                $datos['domicilio_monto'] = $domicilio;
                $datos['domicilio_repartidor_id'] = $repartidor->id;
                $datos['domicilio_repartidor'] = $repartidor->name;
            }

            $fresco->update($datos);

            // Libro de caja: cada cobro de la entrega queda como un movimiento que no se modifica
            $base = [
                'package_id' => $fresco->id,
                'codigo' => $fresco->codigo,
                'lote' => $fresco->lote,
            ];

            // También se anota un recargo perdonado (monto 0), para que los socios lo vean
            if ($recargo > 0 || $montoModificado) {
                Movimiento::create(array_merge($base, [
                    'tipo' => 'recargo',
                    'monto' => $recargo,
                    'metodo' => $recargo > 0 ? $this->metodoCobro : null,
                    'concepto' => "Recargo por almacenaje ({$dias} días)",
                    'calculado' => $calculado,
                    'modificado' => $montoModificado,
                    'nota' => $montoModificado ? trim($this->recargoMotivo) : null,
                ]));
            }

            if ($domicilio > 0) {
                Movimiento::create(array_merge($base, [
                    'tipo' => 'domicilio',
                    'monto' => $domicilio,
                    'metodo' => $this->metodoCobro,
                    'concepto' => 'Entrega a domicilio (lo llevó ' . $repartidor?->name . ')',
                ]));
            }

            return true;
        });

        if (!$entregado) {
            Notification::make()
                ->title('Este paquete ya fue entregado anteriormente')
                ->warning()
                ->send();

            return;
        }

        // El comprobante impreso es para quien retira en la oficina y pagó algo extra
        if (!$paquete->domicilio && $total > 0) {
            $this->imprimirComprobante($paquete->id);
        }

        Notification::make()
            ->title('Paquete entregado correctamente')
            ->body($total > 0 ? 'Cobrado en la entrega: Bs ' . number_format($total, 2) : null)
            ->success()
            ->send();

        $this->paquete = null;
        $this->busqueda = 'ENB-';
        $this->limpiarFormulario();
    }

    /**
     * Reimprime el comprobante de un paquete ya entregado con cobro en la entrega.
     */
    public function reimprimirComprobante(): void
    {
        if (!$this->paquete || $this->paquete->estado !== 'entregado') {
            return;
        }

        try {
            TicketTermico::imprimirEntrega(Package::find($this->paquete->id));

            logger()->info('Reimpresion de comprobante de entrega', [
                'usuario' => auth()->id(),
                'paquete' => $this->paquete->id,
            ]);

            Notification::make()
                ->title('Enviado a la impresora')
                ->success()
                ->send();
        } catch (\Throwable $e) {
            report($e);

            Notification::make()
                ->title('No se pudo imprimir')
                ->body('Revisa que la impresora esté encendida y con papel.')
                ->danger()
                ->send();
        }
    }

    /**
     * La entrega ya quedó guardada: si la impresión falla, solo se avisa.
     */
    private function imprimirComprobante(int $packageId): void
    {
        if (!config('encarbox.imprimir_al_registrar')) {
            return;
        }

        try {
            TicketTermico::imprimirEntrega(Package::find($packageId));
        } catch (\Throwable $e) {
            report($e);

            Notification::make()
                ->title('Se entregó el paquete, pero no se pudo imprimir el comprobante')
                ->body('Búscalo de nuevo y usa "Reimprimir comprobante".')
                ->danger()
                ->persistent()
                ->send();
        }
    }

    private function error(string $mensaje): void
    {
        Notification::make()
            ->title($mensaje)
            ->danger()
            ->send();
    }

    private function numero(string $valor): float
    {
        return (float) max(0, round((float) str_replace(',', '.', trim($valor)), 2));
    }

    private function limpiarFormulario(): void
    {
        $this->telefonoVerificacion = '';
        $this->quienRetira = 'destinatario';
        $this->retiraNombre = '';
        $this->retiraCi = '';
        $this->metodoCobro = 'efectivo';
        $this->cobroConfirmado = false;
        $this->editarRecargo = false;
        $this->recargoMonto = '';
        $this->recargoMotivo = '';
        // Por defecto, quien lleva el paquete es quien tiene la sesión iniciada
        $this->domicilioRepartidorId = (string) ($this->paquete?->domicilio_repartidor_id ?? auth()->id());
        $this->domicilioMonto = ($this->paquete && $this->paquete->domicilio_monto !== null)
            ? number_format((float) $this->paquete->domicilio_monto, 2, '.', '')
            : '';
    }
}