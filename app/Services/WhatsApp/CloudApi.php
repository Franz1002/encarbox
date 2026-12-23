<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappMensaje;
use App\Support\Demo;
use App\Support\EnlacesWhatsapp;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
    public function enviarTexto(string $telefono, string $texto, ?int $packageId = null, ?string $citar = null): array
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $this->numero($telefono),
            'type' => 'text',
            'text' => ['body' => $texto, 'preview_url' => false],
        ];

        // Citar un mensaje anterior (B, 23 de diciembre): el globo sale con la cita, como en WhatsApp
        if (filled($citar)) {
            $payload['context'] = ['message_id' => $citar];
        }

        return $this->enviar($payload, $packageId);
    }

    /**
     * Una reacción a un mensaje del cliente (👍, ❤️…; B, 23 de diciembre). Un emoji vacío la quita. Como el texto libre,
     * solo dentro de las 24 h.
     */
    public function enviarReaccion(string $telefono, string $wamid, string $emoji, ?int $packageId = null): array
    {
        return $this->enviar([
            'messaging_product' => 'whatsapp',
            'to' => $this->numero($telefono),
            'type' => 'reaction',
            'reaction' => ['message_id' => $wamid, 'emoji' => $emoji],
        ], $packageId);
    }

    /**
     * Un texto con un botón debajo que abre una página (solo dentro de las 24 h). Lo usa el seguimiento del paquete: una
     * dirección escrita en el texto, en el celular del cliente, a veces no se puede tocar (4 de diciembre).
     */
    public function enviarBotonEnlace(string $telefono, string $texto, string $boton, string $url, ?int $packageId = null): array
    {
        return $this->enviar([
            'messaging_product' => 'whatsapp',
            'to' => $this->numero($telefono),
            'type' => 'interactive',
            'interactive' => [
                'type' => 'cta_url',
                'body' => ['text' => mb_substr($texto, 0, 1024)],
                'action' => [
                    'name' => 'cta_url',
                    'parameters' => ['display_text' => mb_substr($boton, 0, 20), 'url' => $url],
                ],
            ],
        ], $packageId);
    }

    /** Un pin de mapa de WhatsApp, que se toca y abre el mapa (solo dentro de las 24 h). */
    public function enviarUbicacion(string $telefono, float $lat, float $lng, string $nombre, string $direccion, ?int $packageId = null): array
    {
        return $this->enviar([
            'messaging_product' => 'whatsapp',
            'to' => $this->numero($telefono),
            'type' => 'location',
            'location' => ['latitude' => $lat, 'longitude' => $lng, 'name' => $nombre, 'address' => $direccion],
        ], $packageId);
    }

    /**
     * Un texto que lleva el seguimiento o la dirección de la oficina (App\Support\EnlacesWhatsapp): el seguimiento sale
     * como botón y la oficina como pin, debajo. Si Meta no acepta el botón, sale el texto de siempre, con la dirección
     * escrita: el cliente recibe su respuesta igual. Devuelve la respuesta del mensaje principal.
     */
    public function enviarConEnlaces(string $telefono, string $texto, ?int $packageId = null): array
    {
        $partes = EnlacesWhatsapp::partir($texto);

        if ($partes['boton'] === null && ! $partes['oficina']) {
            return $this->enviarTexto($telefono, $texto, $packageId);
        }

        try {
            $respuesta = $partes['boton'] !== null
                ? $this->enviarBotonEnlace($telefono, $partes['texto'], $partes['boton']['texto'], $partes['boton']['url'], $packageId)
                : $this->enviarTexto($telefono, $partes['texto'], $packageId);
        } catch (RuntimeException $e) {
            Log::warning("WhatsApp: el mensaje con botón no salió, va como texto: {$e->getMessage()}");

            return $this->enviarTexto($telefono, $texto, $packageId);
        }

        if ($partes['oficina']) {
            $oficina = config('encarbox.oficina');
            $sitio = config('encarbox.sitio');

            try {
                $this->enviarUbicacion($telefono, (float) $oficina['lat'], (float) $oficina['lng'], 'Encarbox', $sitio['direccion'] . ', Cochabamba', $packageId);
            } catch (RuntimeException $e) {
                // Sin el pin, la dirección de Google Maps escrita, como antes
                Log::warning("WhatsApp: la ubicación de la oficina no salió: {$e->getMessage()}");
                $this->enviarTexto($telefono, 'Ver en el mapa: ' . $sitio['mapa_url'], $packageId);
            }
        }

        return $respuesta;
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

    /**
     * Mensaje con botones para responder (hasta 3), solo dentro de las 24 h. $botones: id => texto del botón
     * (hasta 20 letras). Lo que toque el cliente vuelve al webhook con ese id (ProcesadorWebhook::responderBoton).
     */
    public function enviarBotones(string $telefono, string $texto, array $botones, ?int $packageId = null): array
    {
        $respuestas = [];

        foreach (array_slice($botones, 0, 3, true) as $id => $titulo) {
            $respuestas[] = ['type' => 'reply', 'reply' => ['id' => (string) $id, 'title' => mb_substr((string) $titulo, 0, 20)]];
        }

        return $this->enviar([
            'messaging_product' => 'whatsapp',
            'to' => $this->numero($telefono),
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button',
                'body' => ['text' => $texto],
                'action' => ['buttons' => $respuestas],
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

    /**
     * Un documento (un PDF, un Excel) con su nombre y un texto debajo. Como el texto libre, solo dentro de las 24 h. Lo
     * manda el personal desde Conversaciones.
     */
    public function enviarDocumento(string $telefono, string $mediaId, string $nombreArchivo, ?string $texto = null, ?int $packageId = null): array
    {
        return $this->enviar([
            'messaging_product' => 'whatsapp',
            'to' => $this->numero($telefono),
            'type' => 'document',
            'document' => array_filter(['id' => $mediaId, 'filename' => $nombreArchivo, 'caption' => $texto]),
        ], $packageId);
    }

    /**
     * Le dice a WhatsApp que el personal leyó lo que mandó el cliente: en su celular, sus mensajes se ponen con las dos
     * palomitas azules (lo eligió Franz el 28 de noviembre, como WhatsApp). Marca ese mensaje y los de antes. En la demo
     * no sale nada.
     */
    public function marcarLeido(string $wamid): void
    {
        if (Demo::activo() || str_starts_with($wamid, 'wamid.demo.')) {
            return;
        }

        $respuesta = Http::withToken((string) config('services.whatsapp.token'))
            ->baseUrl('https://graph.facebook.com/' . config('services.whatsapp.version'))
            ->acceptJson()
            ->timeout(5)
            ->post(config('services.whatsapp.phone_number_id') . '/messages', [
                'messaging_product' => 'whatsapp',
                'status' => 'read',
                'message_id' => $wamid,
            ]);

        if ($respuesta->failed()) {
            throw new RuntimeException('WhatsApp (marcar leído): ' . ($respuesta->json('error.message') ?? 'respuesta ' . $respuesta->status()));
        }
    }

    /** Sube un archivo cualquiera a Meta (una foto, un documento) y devuelve su ID, para enviarlo. */
    public function subirArchivo(string $contenido, string $nombreArchivo, string $mime): string
    {
        return $this->subir($contenido, $nombreArchivo, $mime, 'subir archivo');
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
        // En la demo el cliente es de mentira (la pantalla «Simular cliente»): su comprobante es una imagen de ejemplo
        if (Demo::activo()) {
            return ['contenido' => Demo::comprobanteDeEjemplo(), 'mime' => 'image/png'];
        }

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

    /**
     * Cómo está el número según Meta: el número visible, el nombre, la calidad y el límite de
     * personas por día (TIER_250, TIER_2K…). Solo lee.
     */
    public function datosDelNumero(): array
    {
        return $this->leer(config('services.whatsapp.phone_number_id'), [
            'fields' => 'display_phone_number,verified_name,quality_rating,status,name_status,whatsapp_business_manager_messaging_limit',
        ], 'datos del número');
    }

    /** Las plantillas de la cuenta con su estado (APPROVED, PENDING, REJECTED…) y su categoría. Solo lee. */
    /**
     * Las plantillas con su texto (el cuerpo con sus variables, el encabezado, el pie y los botones), para mostrar en
     * Conversaciones lo que de verdad le llegó al cliente (PlantillasTexto). Solo lee.
     */
    public function plantillasConTexto(): array
    {
        return $this->leer($this->cuenta() . '/message_templates', [
            'fields' => 'name,language,status,components',
            'limit' => 100,
        ], 'texto de las plantillas')['data'] ?? [];
    }

    public function plantillasDeMeta(): array
    {
        return $this->leer($this->cuenta() . '/message_templates', [
            'fields' => 'name,status,category,language',
            'limit' => 100,
        ], 'plantillas')['data'] ?? [];
    }

    /**
     * Lo que Meta cobró entre dos momentos, en la moneda de la cuenta: una fila por día, categoría y
     * tipo (REGULAR se paga; FREE_CUSTOMER_SERVICE y FREE_ENTRY_POINT no). Meta avisa que es
     * aproximado: la cifra exacta es la de su factura. Solo lee.
     *
     * @return array<int, array{start: int, end: int, pricing_type?: string, pricing_category?: string, volume?: int, cost?: float}>
     */
    public function costosDeMeta(int $desde, int $hasta): array
    {
        $datos = $this->leer($this->cuenta(), [
            'fields' => "pricing_analytics.start({$desde}).end({$hasta}).granularity(DAILY).dimensions(PRICING_CATEGORY,PRICING_TYPE)",
        ], 'costos');

        return collect($datos['pricing_analytics']['data'] ?? [])
            ->flatMap(fn (array $bloque): array => $bloque['data_points'] ?? [])
            ->values()
            ->all();
    }

    /**
     * Crea una plantilla en la cuenta y la manda a revisión de Meta (whatsapp:crear-plantillas). Devuelve lo que
     * contesta Meta: su id y su estado (PENDING mientras la revisan). Lanza el error de Meta tal cual, sin la clave.
     */
    public function crearPlantilla(array $definicion): array
    {
        $respuesta = $this->http()->timeout(30)->post($this->cuenta() . '/message_templates', $definicion);

        if ($respuesta->failed()) {
            $error = $respuesta->json('error.error_user_msg') ?? $respuesta->json('error.message') ?? 'respuesta ' . $respuesta->status();

            throw new RuntimeException('WhatsApp (crear plantilla): ' . $error);
        }

        return (array) $respuesta->json();
    }

    /**
     * Sube el archivo de ejemplo del encabezado de una plantilla (el ticket en PDF) con la subida por partes de Meta, y
     * devuelve lo que la plantilla usa como ejemplo («header_handle»). Necesita el id de la app de Meta: si no se da, se
     * le pregunta a Meta por la app de la clave.
     */
    public function subirEjemploDePlantilla(string $contenido, string $nombreArchivo, string $mime, ?string $appId = null): string
    {
        $appId = filled($appId) ? $appId : (string) ($this->http()->get('app')->json('id') ?? '');

        if ($appId === '') {
            throw new RuntimeException('WhatsApp (subir el ejemplo): no se encontró el id de la app de Meta. Pásalo con --app=');
        }

        $sesion = $this->http()->post($appId . '/uploads', [
            'file_name' => $nombreArchivo,
            'file_length' => strlen($contenido),
            'file_type' => $mime,
        ]);

        if ($sesion->failed() || ! $sesion->json('id')) {
            throw new RuntimeException('WhatsApp (subir el ejemplo): ' . ($sesion->json('error.message') ?? 'respuesta ' . $sesion->status()));
        }

        // Esta subida pide la clave como «OAuth …», no como «Bearer …»
        $subida = Http::withHeaders(['Authorization' => 'OAuth ' . config('services.whatsapp.token'), 'file_offset' => '0'])
            ->baseUrl('https://graph.facebook.com/' . config('services.whatsapp.version'))
            ->acceptJson()
            ->timeout(60)
            ->withBody($contenido, $mime)
            ->post((string) $sesion->json('id'));

        if ($subida->failed() || ! $subida->json('h')) {
            throw new RuntimeException('WhatsApp (subir el ejemplo): ' . ($subida->json('error.message') ?? 'respuesta ' . $subida->status()));
        }

        return (string) $subida->json('h');
    }

    /** La cuenta de mensajes (WABA): de ella cuelgan las plantillas y los costos. */
    private function cuenta(): string
    {
        $cuenta = (string) config('services.whatsapp.waba_id');

        if ($cuenta === '') {
            throw new RuntimeException('WhatsApp: falta WHATSAPP_WABA_ID en el .env');
        }

        return $cuenta;
    }

    /** Una consulta a Meta que no cambia nada. Con poco tiempo de espera: es para mostrar en una pantalla. */
    private function leer(string $ruta, array $parametros, string $paso): array
    {
        $respuesta = $this->http()->timeout(8)->get($ruta, $parametros);

        if ($respuesta->failed()) {
            throw new RuntimeException("WhatsApp ({$paso}): " . ($respuesta->json('error.message') ?? 'respuesta ' . $respuesta->status()));
        }

        return (array) $respuesta->json();
    }

    private function subir(string $contenido, string $nombreArchivo, string $mime, string $paso): string
    {
        // En la demo no se sube nada a Meta: el mensaje que lo usa tampoco sale
        if (Demo::activo()) {
            return 'demo-' . Str::lower(Str::random(16));
        }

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
        $registro = [
            'package_id' => $packageId,
            'direccion' => 'saliente',
            'telefono' => $payload['to'],
            'tipo' => $payload['type'],
            'plantilla' => $payload['template']['name'] ?? null,
            'contenido' => $payload['text']['body']
                ?? $payload['interactive']['body']['text']
                ?? $payload['image']['caption']
                ?? $payload['document']['caption']
                ?? $payload['reaction']['emoji']
                ?? null,
            'payload' => $payload,
        ];

        // En la demo nada sale a Meta: el mensaje queda en Conversaciones como entregado y se muestra en la pantalla
        // de quien lo provocó, para ver qué le llegaría al cliente (App\Support\Demo)
        if (Demo::activo()) {
            $wamid = 'wamid.demo.' . Str::lower(Str::random(24));
            WhatsappMensaje::create($registro + ['wamid' => $wamid, 'estado' => 'delivered']);
            Demo::mostrarWhatsapp($payload);

            return ['messages' => [['id' => $wamid]]];
        }

        $respuesta = $this->http()->post(config('services.whatsapp.phone_number_id') . '/messages', $payload);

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