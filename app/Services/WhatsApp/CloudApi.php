<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappMensaje;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CloudApi
{
    /** Envía una plantilla aprobada. $componentes lleva las variables, encabezado y botones. */
    public function enviarPlantilla(
        string $telefono,
        string $plantilla,
        string $idioma = 'es',
        array $componentes = [],
        ?int $packageId = null,
    ): array {
        $template = [
            'name' => $plantilla,
            'language' => ['code' => $idioma],
        ];

        if ($componentes) {
            $template['components'] = $componentes;
        }

        return $this->enviar([
            'messaging_product' => 'whatsapp',
            'to' => $this->numero($telefono),
            'type' => 'template',
            'template' => $template,
        ], $packageId);
    }

    /** Texto libre: solo funciona dentro de las 24 h desde el último mensaje del cliente. */
    public function enviarTexto(string $telefono, string $texto, ?int $packageId = null): array
    {
        return $this->enviar([
            'messaging_product' => 'whatsapp',
            'to' => $this->numero($telefono),
            'type' => 'text',
            'text' => ['body' => $texto, 'preview_url' => false],
        ], $packageId);
    }

    /** Mensaje con el botón "Enviar ubicación" de WhatsApp (solo dentro de las 24 h). */
    public function enviarPedidoUbicacion(string $telefono, string $texto, ?int $packageId = null): array
    {
        return $this->enviar([
            'messaging_product' => 'whatsapp',
            'to' => $this->numero($telefono),
            'type' => 'interactive',
            'interactive' => [
                'type' => 'location_request_message',
                'body' => ['text' => $texto],
                'action' => ['name' => 'send_location'],
            ],
        ], $packageId);
    }

    /** Imagen con un texto debajo. Como el texto libre, solo funciona dentro de las 24 h. */
    public function enviarImagen(string $telefono, string $mediaId, ?string $texto = null, ?int $packageId = null): array
    {
        return $this->enviar([
            'messaging_product' => 'whatsapp',
            'to' => $this->numero($telefono),
            'type' => 'image',
            'image' => array_filter(['id' => $mediaId, 'caption' => $texto]),
        ], $packageId);
    }

    /** Sube un PDF a Meta y devuelve su ID, para usarlo como encabezado de una plantilla. */
    public function subirDocumento(string $contenido, string $nombreArchivo): string
    {
        return $this->subir($contenido, $nombreArchivo, 'application/pdf', 'subir PDF');
    }

    /** Sube una imagen (PNG o JPG) a Meta y devuelve su ID, para enviarla con enviarImagen(). */
    public function subirImagen(string $contenido, string $nombreArchivo, string $mime): string
    {
        return $this->subir($contenido, $nombreArchivo, $mime, 'subir imagen');
    }

    /**
     * Baja un archivo que envió un cliente (una foto, un PDF). Meta lo entrega en dos pasos:
     * primero la dirección del archivo, que dura unos minutos, y después el archivo.
     *
     * @return array{contenido: string, mime: string}
     */
    public function descargarMedia(string $mediaId, int $maxBytes = 10485760): array
    {
        $datos = $this->http()->get($mediaId);

        if ($datos->failed() || !$datos->json('url')) {
            throw new RuntimeException('WhatsApp (ubicar archivo): ' . ($datos->json('error.message') ?? $datos->body()));
        }

        if ((int) $datos->json('file_size') > $maxBytes) {
            throw new RuntimeException('WhatsApp (bajar archivo): el archivo pesa demasiado.');
        }

        $archivo = Http::withToken(config('services.whatsapp.token'))
            ->withUserAgent('curl/8.4.0')
            ->timeout(30)
            ->get($datos->json('url'));

        if ($archivo->failed() || str_starts_with((string) $archivo->header('Content-Type'), 'text/html')) {
            throw new RuntimeException('WhatsApp (bajar archivo): respuesta ' . $archivo->status());
        }

        return [
            'contenido' => $archivo->body(),
            'mime' => strtolower(trim(explode(';', (string) $datos->json('mime_type'))[0])),
        ];
    }

    private function subir(string $contenido, string $nombreArchivo, string $mime, string $paso): string
    {
        $respuesta = $this->http()
            ->attach('file', $contenido, $nombreArchivo, ['Content-Type' => $mime])
            ->post(config('services.whatsapp.phone_number_id') . '/media', [
                'messaging_product' => 'whatsapp',
                'type' => $mime,
            ]);

        if ($respuesta->failed() || !$respuesta->json('id')) {
            throw new RuntimeException("WhatsApp ({$paso}): " . ($respuesta->json('error.message') ?? $respuesta->body()));
        }

        return $respuesta->json('id');
    }

    private function enviar(array $payload, ?int $packageId): array
    {
        $respuesta = $this->http()->post(config('services.whatsapp.phone_number_id') . '/messages', $payload);

        $registro = [
            'package_id' => $packageId,
            'direccion' => 'saliente',
            'telefono' => $payload['to'],
            'tipo' => $payload['type'],
            'plantilla' => $payload['template']['name'] ?? null,
            'contenido' => $payload['text']['body']
                ?? $payload['interactive']['body']['text']
                ?? $payload['image']['caption']
                ?? null,
            'payload' => $payload,
        ];

        if ($respuesta->failed()) {
            $error = $respuesta->json('error.message') ?? $respuesta->body();

            WhatsappMensaje::create($registro + ['estado' => 'failed', 'error' => $error]);

            throw new RuntimeException('WhatsApp: ' . $error);
        }

        WhatsappMensaje::create($registro + [
            'wamid' => $respuesta->json('messages.0.id'),
            'estado' => 'sent',
        ]);

        return $respuesta->json();
    }

    private function http(): PendingRequest
    {
        $token = config('services.whatsapp.token');

        if (!$token || !config('services.whatsapp.phone_number_id')) {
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