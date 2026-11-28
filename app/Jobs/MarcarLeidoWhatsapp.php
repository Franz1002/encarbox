<?php

namespace App\Jobs;

use App\Services\WhatsApp\CloudApi;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Le dice a WhatsApp que el personal leyó los mensajes de un cliente (las palomitas azules en su celular). Corre
 * apenas termina de responder la página (Conversaciones::marcarVista lo manda con afterResponse): quien abrió la
 * conversación no espera a Meta. Si falla, queda en el registro y nada más: no frena nada.
 */
class MarcarLeidoWhatsapp
{
    use Dispatchable, Queueable;

    public function __construct(public string $wamid)
    {
    }

    public function handle(CloudApi $api): void
    {
        try {
            $api->marcarLeido($this->wamid);
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no se pudo marcar como leído: ' . Str::limit($e->getMessage(), 160));
        }
    }
}
