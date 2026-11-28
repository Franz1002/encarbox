<?php

namespace App\Jobs;

use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\ArchivosWhatsapp;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Baja de Meta el archivo de un mensaje que llegó (una foto, un audio, un documento) y lo guarda para Conversaciones
 * (ArchivosWhatsapp). Va en la cola: el webhook le responde a Meta en el momento, sin esperar la descarga. En el
 * hosting aparece hasta un minuto después. Si falla, lo anota en el mensaje y no lo reintenta.
 */
class GuardarArchivoWhatsapp implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $mensajeId)
    {
    }

    public function handle(): void
    {
        $mensaje = WhatsappMensaje::query()->find($this->mensajeId);

        if ($mensaje !== null) {
            ArchivosWhatsapp::guardarEntrante($mensaje);
        }
    }
}
