<?php

namespace App\Livewire;

use App\Models\Package;
use App\Services\ComprobanteRemitente;
use App\Services\TicketTermico;
use App\Services\WhatsApp\AvisosWhatsapp;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * El aviso grande, arriba en todas las pantallas del panel, de los comprobantes que se pidieron
 * por WhatsApp y no le llegaron al remitente (App\Services\ComprobanteRemitente::sinEntregar()).
 *
 * No es una notificación que se va sola: el remitente cree que lo va a recibir, así que se queda
 * hasta que alguien lo resuelve (lo reenvía bien, se lo da impreso) o quita el aviso.
 * Lo agrega al panel App\Providers\PwaServiceProvider.
 */
class AvisoComprobantes extends Component
{
    public function reenviar(int $id): void
    {
        if (! $paquete = $this->paquete($id)) {
            return;
        }

        $envio = app(AvisosWhatsapp::class)->enviarComprobante($paquete);

        if ($envio['enviado']) {
            Notification::make()
                ->title('Comprobante enviado otra vez')
                ->body('Si WhatsApp no lo entrega, este aviso vuelve a aparecer.')
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title('No se pudo enviar el comprobante')
            ->body($envio['motivo'])
            ->warning()
            ->persistent()
            ->send();
    }

    /** El mismo comprobante en papel, para dárselo o archivarlo. Los talones ya salieron al registrar. */
    public function imprimir(int $id): void
    {
        if (! $paquete = $this->paquete($id)) {
            return;
        }

        try {
            TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($paquete), conTalones: false);

            logger()->info('Reimpresion de tickets', ['usuario' => auth()->id(), 'paquete' => $paquete->id, 'que' => 'ticket']);

            Notification::make()->title('Enviado a la impresora')->success()->send();
        } catch (\Throwable $e) {
            report($e);

            Notification::make()
                ->title('No se pudo imprimir')
                ->body('Revisa que la impresora esté encendida y con papel.')
                ->danger()
                ->send();
        }
    }

    public function quitar(int $id): void
    {
        if (! $paquete = $this->paquete($id)) {
            return;
        }

        ComprobanteRemitente::cerrarAviso($paquete);

        // Queda anotado quién lo quitó: el comprobante no llegó y alguien decidió que ya estaba resuelto
        logger()->info('Aviso de comprobante sin entregar quitado', ['usuario' => auth()->id(), 'paquete' => $paquete->id]);
    }

    public function render(): View
    {
        return view('livewire.aviso-comprobantes', [
            'avisos' => auth()->check() ? ComprobanteRemitente::sinEntregar() : collect(),
        ]);
    }

    /** Solo los recibos que de verdad están en el aviso: el ID llega desde el navegador. */
    private function paquete(int $id): ?Package
    {
        if (! auth()->check() || ! ComprobanteRemitente::sinEntregar()->contains('id', $id)) {
            return null;
        }

        return Package::find($id);
    }
}
