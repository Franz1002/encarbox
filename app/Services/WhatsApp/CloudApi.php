<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CloudApi
{
    /** Envía una plantilla aprobada. $componentes lleva las variables, encabezado y botones. */
    public function enviarPlantilla(string $telefono, string $plantilla, string $idioma = 'es', array $componentes = []): array
    {
        $template = [
            'name'     => $plantilla,
            'language' => ['code' => $idioma],
        ];

        if ($componentes) {
            $template['components'] = $componentes;
        }

        return $this->enviar([
            'messaging_product' => 'whatsapp',
            'to'                => $this->numero($telefono),
            'type'              => 'template',
            'template'          => $template,
        ]);
    }

    /** Texto libre: solo funciona dentro de las 24 h desde el último mensaje del cliente. */
    public function enviarTexto(string $telefono, string $texto): array
    {
        return $this->enviar([
            'messaging_product' => 'whatsapp',
            'to'                => $this->numero($telefono),
            'type'              => 'text',
            'text'              => ['body' => $texto, 'preview_url' => false],
        ]);
    }

    private function enviar(array $payload): array
    {
        $respuesta = $this->http()->post(config('services.whatsapp.phone_number_id') . '/messages', $payload);

        if ($respuesta->failed()) {
            throw new RuntimeException('WhatsApp: ' . ($respuesta->json('error.message') ?? $respuesta->body()));
        }

        return $respuesta->json();
    }

    private function http(): PendingRequest
    {
        $token = config('services.whatsapp.token');

        if (! $token || ! config('services.whatsapp.phone_number_id')) {
            throw new RuntimeException('WhatsApp: faltan WHATSAPP_TOKEN o WHATSAPP_PHONE_NUMBER_ID en el .env');
        }

        return Http::withToken($token)
            ->baseUrl('https://graph.facebook.com/' . config('services.whatsapp.version'))
            ->acceptJson()
            ->timeout(15)
            ->retry(2, 500, throw: false);
    }

    /** La API espera solo dígitos con código de país: 59162208746 */
    private function numero(string $telefono): string
    {
        return preg_replace('/\D/', '', $telefono);
    }
}