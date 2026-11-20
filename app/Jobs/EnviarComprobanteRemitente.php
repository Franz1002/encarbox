<?php

namespace App\Jobs;

use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Services\ComprobanteRemitente;
use App\Services\WhatsApp\AvisosWhatsapp;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Envía al remitente, por WhatsApp, el comprobante de un recibo recién registrado.
 * Es un trabajo por recibo, no por paquete: aunque deje 20 paquetes, recibe un solo mensaje.
 */
class EnviarComprobanteRemitente implements ShouldQueue
{
    use Queueable;

    /** Intentos si Meta falla: al minuto y a los 5 minutos. */
    public int $tries = 3;

    public array $backoff = [60, 300];

    /** $packageId: cualquier paquete del recibo. */
    public function __construct(public int $packageId)
    {
    }

    public function handle(AvisosWhatsapp $avisos): void
    {
        $paquete = Package::find($this->packageId);

        if (!$paquete || !$paquete->remitente_telefono) {
            return;
        }

        if (WhatsappBaja::estaDeBaja($paquete->remitente_telefono)) {
            return;
        }

        // Si ya salió bien, no se repite (por ejemplo, en un reintento de la cola)
        if (ComprobanteRemitente::yaEnviado(ComprobanteRemitente::paquetes($paquete))) {
            return;
        }

        $avisos->comprobanteAlRemitente($paquete);
    }
}
