<?php

namespace App\Filament\Pages;

use App\Models\Package;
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

    // Quién retira y cobro del recargo
    public string $quienRetira = 'destinatario'; // destinatario | otro
    public string $retiraNombre = '';
    public string $retiraCi = '';
    public string $metodoRecargo = 'efectivo';   // efectivo | qr
    public bool $recargoCobrado = false;

    public function mount(): void
    {
        $this->busqueda = 'ENB-';
    }

    public function updatedBusqueda(): void
    {
        $valor = strtoupper(trim($this->busqueda));

        // Si se escanea el adhesivo (REF-0457) se deja tal cual; si no, se asegura el prefijo ENB-
        if ($valor !== '' && ! str_contains($valor, 'REF') && ! str_starts_with($valor, 'ENB-')) {
            $valor = 'ENB-' . $valor;
        }

        $this->busqueda = $valor;
        $this->paquete = null;
        $this->ocultarSugerencias = false;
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

        if (! $this->paquete) {
            Notification::make()
                ->title('No se encontró ningún paquete con ese código')
                ->danger()
                ->send();
        }

        $this->limpiarFormulario();
        $this->ocultarSugerencias = true;
    }

    public function confirmarEntrega(): void
    {
        if (! $this->paquete) {
            return;
        }

        // Se vuelve a leer de la base para no confiar en datos viejos de la pantalla
        $paquete = Package::find($this->paquete->id);

        if (! $paquete || $paquete->estado === 'entregado') {
            Notification::make()
                ->title('Este paquete ya fue entregado anteriormente')
                ->warning()
                ->send();

            return;
        }

        $ingresado = Telefono::normalizar($this->telefonoVerificacion);
        $guardado = Telefono::normalizar($paquete->destinatario_telefono);

        if ($ingresado === null || $ingresado !== $guardado) {
            Notification::make()
                ->title('El celular no coincide con el registrado. Verifica antes de entregar.')
                ->danger()
                ->send();

            return;
        }

        $retiraOtro = $this->quienRetira === 'otro';

        if ($retiraOtro && (trim($this->retiraNombre) === '' || trim($this->retiraCi) === '')) {
            Notification::make()
                ->title('Si retira otra persona, anota su nombre y su carnet')
                ->danger()
                ->send();

            return;
        }

        $recargo = $paquete->recargoPendiente();

        if ($recargo > 0 && ! $this->recargoCobrado) {
            Notification::make()
                ->title('Cobra el recargo de Bs ' . number_format($recargo, 2) . ' y márcalo antes de entregar')
                ->danger()
                ->send();

            return;
        }

        $dias = $paquete->diasAlmacenaje();

        $entregado = DB::transaction(function () use ($paquete, $retiraOtro, $recargo, $dias) {
            $fresco = Package::lockForUpdate()->find($paquete->id);

            if ($fresco->estado === 'entregado') {
                return false;
            }

            $fresco->update([
                'estado' => 'entregado',
                'entregado_por' => auth()->id(),
                'fecha_entrega' => now(),
                'retirado_por' => $retiraOtro ? trim($this->retiraNombre) : $fresco->destinatario_nombre,
                'retirado_por_ci' => $retiraOtro ? trim($this->retiraCi) : $fresco->destinatario_ci,
                'dias_almacenaje' => $dias,
                'recargo_cobrado' => $recargo,
                'metodo_pago_entrega' => $recargo > 0 ? $this->metodoRecargo : null,
            ]);

            return true;
        });

        if (! $entregado) {
            Notification::make()
                ->title('Este paquete ya fue entregado anteriormente')
                ->warning()
                ->send();

            return;
        }

        // El comprobante impreso solo sale cuando se cobró recargo
        if ($recargo > 0) {
            $this->imprimirComprobante($paquete->id);
        }

        Notification::make()
            ->title('Paquete entregado correctamente')
            ->body($recargo > 0 ? 'Recargo cobrado: Bs ' . number_format($recargo, 2) . " ({$dias} días de almacenaje)" : null)
            ->success()
            ->send();

        $this->paquete = null;
        $this->busqueda = 'ENB-';
        $this->limpiarFormulario();
    }

    /**
     * Reimprime el comprobante de un paquete ya entregado con recargo.
     */
    public function reimprimirComprobante(): void
    {
        if (! $this->paquete || $this->paquete->estado !== 'entregado') {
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
        if (! config('encarbox.imprimir_al_registrar')) {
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

    private function limpiarFormulario(): void
    {
        $this->telefonoVerificacion = '';
        $this->quienRetira = 'destinatario';
        $this->retiraNombre = '';
        $this->retiraCi = '';
        $this->metodoRecargo = 'efectivo';
        $this->recargoCobrado = false;
    }
}