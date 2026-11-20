<?php

namespace App\Livewire;

use App\Models\Package;
use App\Services\AvisoDestinatario;
use App\Services\ComprobanteRemitente;
use App\Services\TicketTermico;
use App\Services\WhatsApp\AvisosWhatsapp;
use App\Support\Permisos;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Component;

/**
 * El aviso grande, arriba en todas las pantallas del panel, de los mensajes de WhatsApp que se
 * pidieron y no llegaron. Nació para los comprobantes del remitente (de ahí el nombre) y muestra
 * también los avisos a destinatarios:
 * - "aviso": el destinatario no se enteró de que tiene un paquete (App\Services\AvisoDestinatario);
 * - "comprobante": el remitente no recibió su comprobante (App\Services\ComprobanteRemitente).
 *
 * No es una notificación que se va sola: alguien espera ese mensaje, así que se queda hasta que
 * se resuelve (se reenvía bien, se imprime, se lo llama) o alguien quita el aviso.
 * Lo agrega al panel App\Providers\PwaServiceProvider.
 */
class AvisoComprobantes extends Component
{
    public function reenviar(string $tipo, int $id): void
    {
        if (! $paquete = $this->paquete($tipo, $id)) {
            return;
        }

        $envio = $tipo === 'aviso'
            ? app(AvisosWhatsapp::class)->enviarAviso($paquete)
            : app(AvisosWhatsapp::class)->enviarComprobante($paquete);

        if ($envio['enviado']) {
            Notification::make()
                ->title($tipo === 'aviso' ? 'Aviso enviado otra vez' : 'Comprobante enviado otra vez')
                ->body('Si WhatsApp no lo entrega, este aviso vuelve a aparecer.')
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title($tipo === 'aviso' ? 'No se pudo enviar el aviso' : 'No se pudo enviar el comprobante')
            ->body($envio['motivo'])
            ->warning()
            ->persistent()
            ->send();
    }

    /** El comprobante del remitente en papel, para dárselo o archivarlo. Los talones ya salieron al registrar. */
    public function imprimir(int $id): void
    {
        if (! $paquete = $this->paquete('comprobante', $id)) {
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

    public function quitar(string $tipo, int $id): void
    {
        if (! $paquete = $this->paquete($tipo, $id)) {
            return;
        }

        $tipo === 'aviso' ? AvisoDestinatario::cerrarAviso($paquete) : ComprobanteRemitente::cerrarAviso($paquete);

        // Queda anotado quién lo quitó: el mensaje no llegó y alguien decidió que ya estaba resuelto
        logger()->info('Aviso de WhatsApp sin entregar quitado', ['usuario' => auth()->id(), 'paquete' => $paquete->id, 'tipo' => $tipo]);
    }

    public function render(): View
    {
        return view('livewire.aviso-comprobantes', ['avisos' => $this->avisos()]);
    }

    /**
     * Todo lo que no llegó, primero los destinatarios: sin su aviso no saben que tienen un paquete.
     *
     * @return Collection<int, array{tipo: string, id: int, titulo: string, persona: string, motivo: string, cuando: \Illuminate\Support\Carbon}>
     */
    private function avisos(): Collection
    {
        // Es trabajo de la oficina (caja y administradores): el repartidor no lo ve ni lo resuelve
        if (! auth()->check() || ! Permisos::puede(Permisos::REGISTRAR)) {
            return collect();
        }

        $destinatarios = AvisoDestinatario::sinEntregar()->map(fn (array $a): array => [
            'tipo' => 'aviso',
            'id' => $a['id'],
            'titulo' => "Paquete {$a['codigo']}: el destinatario no recibió el aviso",
            'persona' => "{$a['destinatario']} · {$a['telefono']}",
            'motivo' => $a['motivo'],
            'cuando' => $a['cuando'],
        ]);

        $remitentes = ComprobanteRemitente::sinEntregar()->map(fn (array $a): array => [
            'tipo' => 'comprobante',
            'id' => $a['id'],
            'titulo' => "Recibo {$a['recibo']}: el remitente no recibió su comprobante",
            'persona' => "{$a['remitente']} · {$a['telefono']} · {$a['cantidad']}",
            'motivo' => $a['motivo'],
            'cuando' => $a['cuando'],
        ]);

        return $destinatarios->concat($remitentes)->values();
    }

    /** Solo lo que de verdad está en el aviso: el tipo y el ID llegan desde el navegador. */
    private function paquete(string $tipo, int $id): ?Package
    {
        if (! $this->avisos()->contains(fn (array $a): bool => $a['tipo'] === $tipo && $a['id'] === $id)) {
            return null;
        }

        return Package::find($id);
    }
}
