<?php

namespace App\Jobs;

use App\Services\AvisoDestinatario;
use App\Models\Package;
use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\AvisosWhatsapp;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use App\Models\WhatsappBaja;

class EnviarAvisoWhatsapp implements ShouldQueue
{
    use Queueable;

    /** Intentos si Meta falla: al minuto y a los 5 minutos. */
    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public int $packageId)
    {
    }

    public function handle(AvisosWhatsapp $avisos): void
    {
        $paquete = Package::find($this->packageId);

        if (!$paquete || $paquete->estado !== 'pendiente' || !$paquete->destinatario_telefono) {
            return;
        }
        if (WhatsappBaja::estaDeBaja($paquete->destinatario_telefono)) {
            return;
        }

        // Si ya se envió un aviso que no falló, no se repite (por ejemplo, en un reintento).
        // Solo cuentan las dos plantillas del aviso: el comprobante del remitente queda anotado
        // en el primer paquete del recibo y no es un aviso a su destinatario.
        $yaEnviado = WhatsappMensaje::where('package_id', $paquete->id)
            ->where('direccion', 'saliente')
            ->whereIn('plantilla', AvisoDestinatario::plantillas())
            ->where('estado', '!=', 'failed')
            // Si llegó de otra sucursal, el aviso de cuando esperaba en la de antes no cuenta: ese decía otra dirección
            // (App\Services\Traslados::mandar)
            ->when($paquete->llego_at !== null, fn ($q) => $q->where('created_at', '>=', $paquete->llego_at))
            ->exists();

        if ($yaEnviado) {
            return;
        }

        $avisos->avisarDestinatario($paquete);
    }
}