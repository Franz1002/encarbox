<?php

namespace App\Jobs;

use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Services\WhatsApp\CloudApi;
use App\Services\WhatsApp\CobroWhatsapp;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * El mensaje de gracias al cliente cuando se le entrega un domicilio (28 de noviembre, a pedido de Franz): «Hola, María.
 * Entregamos su paquete ENB-K3A7UV. ¡Gracias por confiar en Encarbox!».
 *
 * Es un texto libre, no una plantilla: sale solo si el cliente escribió en las últimas 24 horas
 * (CobroWhatsapp::puedeResponder), y así es gratis. Fuera de ese rango no se manda nada: WhatsApp no lo dejaría, y
 * una plantilla se pagaría. Tampoco a quien pidió la baja. Va en la cola (en el hosting, hasta un minuto después) y
 * nunca frena la entrega; se mira todo al salir.
 */
class AgradecerEntrega implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $paqueteId)
    {
        $this->afterCommit();
    }

    /** El texto, de «usted», con el primer nombre del destinatario. */
    public static function mensaje(Package $paquete): string
    {
        $nombre = trim((string) (preg_split('/\s+/u', trim((string) $paquete->destinatario_nombre))[0] ?? ''));

        return ($nombre !== '' ? "Hola, {$nombre}. " : 'Hola. ')
            . "Entregamos su paquete {$paquete->codigo}. ¡Gracias por confiar en Encarbox!\n\n"
            // «¿Cómo le fue?» (3 de diciembre): la calificación está en el seguimiento de su paquete
            . '¿Cómo le fue? Cuéntenos aquí: ' . \App\Services\SeguimientoPaquete::enlace($paquete);
    }

    /** ¿Se le manda? Un domicilio entregado, con WhatsApp encendido, dentro de las 24 horas y sin la baja. */
    public static function corresponde(Package $paquete): bool
    {
        return (bool) config('encarbox.whatsapp_api_enabled')
            && $paquete->domicilio
            && $paquete->estado === 'entregado'
            && filled($paquete->destinatario_telefono)
            && ! WhatsappBaja::estaDeBaja($paquete->destinatario_telefono)
            && CobroWhatsapp::puedeResponder($paquete->destinatario_telefono);
    }

    public function handle(CloudApi $api): void
    {
        $paquete = Package::query()->find($this->paqueteId);

        if ($paquete === null || ! self::corresponde($paquete)) {
            return;
        }

        try {
            $api->enviarConEnlaces($paquete->destinatario_telefono, self::mensaje($paquete), $paquete->id);
        } catch (Throwable $e) {
            Log::warning("WhatsApp: no se pudo mandar el gracias del paquete {$paquete->codigo}: " . Str::limit($e->getMessage(), 160));
        }
    }
}
