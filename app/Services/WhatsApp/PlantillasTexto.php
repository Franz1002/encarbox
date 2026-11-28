<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappMensaje;
use App\Support\Demo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * El texto de verdad de una plantilla, para verla en Conversaciones como le llegó al cliente (28 de noviembre, a pedido
 * de Franz): el sistema guarda qué plantilla mandó y con qué datos (el nombre, el número de paquete), pero el texto
 * aprobado está en Meta. Se le pide una vez por día (CloudApi::plantillasConTexto) y se llenan sus variables con lo que
 * se mandó. Si Meta no responde, la conversación sigue con el resumen de siempre («Aviso: tiene un paquete…»), y no se
 * vuelve a preguntar hasta 10 minutos después: la página se actualiza cada 10 segundos.
 */
final class PlantillasTexto
{
    private const CLAVE = 'whatsapp.plantillas.texto.v1';

    private const CLAVE_FALLO = 'whatsapp.plantillas.texto.fallo';

    /**
     * Lo que le llegó al cliente: el texto con sus datos, los botones y el nombre del PDF, si llevaba. Null si no se sabe
     * el texto de esa plantilla.
     *
     * @return array{texto: string, botones: array<int, string>, pdf: ?string, pie: ?string}|null
     */
    public static function de(WhatsappMensaje $m): ?array
    {
        $enviada = (array) ($m->payload['template'] ?? []);
        $nombre = (string) ($enviada['name'] ?? $m->plantilla ?? '');

        if ($nombre === '') {
            return null;
        }

        $idioma = (string) ($enviada['language']['code'] ?? 'es');
        $plantilla = self::todas()[$nombre . '|' . $idioma] ?? self::todas()[$nombre] ?? null;

        if ($plantilla === null || blank($plantilla['cuerpo'])) {
            return null;
        }

        $datos = self::datos($enviada);

        return [
            'texto' => self::llenar($plantilla['cuerpo'], $datos['body']),
            'pie' => filled($plantilla['pie']) ? (string) $plantilla['pie'] : null,
            'botones' => $plantilla['botones'],
            'pdf' => $datos['pdf'],
        ];
    }

    /** Las plantillas de la cuenta, por «nombre|idioma» y por nombre. Vacío si no hay cómo pedirlas o Meta falló. */
    private static function todas(): array
    {
        // Dentro de un mismo pedido se piden una vez (un hilo tiene muchas plantillas). En el contenedor y no en una
        // variable estática: cada pedido, y cada prueba, empieza de cero
        if (app()->bound(self::CLAVE)) {
            return app(self::CLAVE);
        }

        $plantillas = self::buscar();
        app()->instance(self::CLAVE, $plantillas);

        return $plantillas;
    }

    private static function buscar(): array
    {
        if (! config('encarbox.whatsapp_api_enabled') || Demo::activo()
            || blank(config('services.whatsapp.token')) || blank(config('services.whatsapp.waba_id'))) {
            return [];
        }

        $guardadas = Cache::get(self::CLAVE);

        if (is_array($guardadas)) {
            return $guardadas;
        }

        if (Cache::has(self::CLAVE_FALLO)) {
            return [];
        }

        try {
            $plantillas = self::ordenar(app(CloudApi::class)->plantillasConTexto());
            Cache::put(self::CLAVE, $plantillas, now()->addDay());

            return $plantillas;
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no se pudo traer el texto de las plantillas: ' . mb_substr($e->getMessage(), 0, 160));
            Cache::put(self::CLAVE_FALLO, true, now()->addMinutes(10));

            return [];
        }
    }

    /** Para las pruebas y para «Actualizar» en Costos: que se vuelvan a pedir. */
    public static function olvidar(): void
    {
        app()->forgetInstance(self::CLAVE);
        Cache::forget(self::CLAVE);
        Cache::forget(self::CLAVE_FALLO);
    }

    /** De lo que devuelve Meta, lo que hace falta para dibujarla. */
    private static function ordenar(array $deMeta): array
    {
        $plantillas = [];

        foreach ($deMeta as $p) {
            $cuerpo = null;
            $pie = null;
            $botones = [];

            foreach ((array) ($p['components'] ?? []) as $c) {
                match (strtoupper((string) ($c['type'] ?? ''))) {
                    'BODY' => $cuerpo = (string) ($c['text'] ?? ''),
                    'FOOTER' => $pie = (string) ($c['text'] ?? ''),
                    'BUTTONS' => $botones = collect((array) ($c['buttons'] ?? []))
                        ->map(fn ($b): string => (string) ($b['text'] ?? ''))
                        ->filter()
                        ->values()
                        ->all(),
                    default => null,
                };
            }

            $datos = ['cuerpo' => $cuerpo, 'pie' => $pie, 'botones' => $botones];
            $nombre = (string) ($p['name'] ?? '');

            if ($nombre === '') {
                continue;
            }

            $plantillas[$nombre . '|' . ($p['language'] ?? 'es')] = $datos;
            // Por nombre, la aprobada (si hay varias en distintos idiomas)
            if (! isset($plantillas[$nombre]) || ($p['status'] ?? '') === 'APPROVED') {
                $plantillas[$nombre] = $datos;
            }
        }

        return $plantillas;
    }

    /**
     * Lo que se mandó en cada variable: por nombre («nombre_destinatario») y por orden («1»), y el nombre del PDF.
     *
     * @return array{body: array<string, string>, pdf: ?string}
     */
    private static function datos(array $enviada): array
    {
        $body = [];
        $pdf = null;

        foreach ((array) ($enviada['components'] ?? []) as $c) {
            $tipo = strtolower((string) ($c['type'] ?? ''));
            $orden = 1;

            foreach ((array) ($c['parameters'] ?? []) as $parametro) {
                if (($parametro['type'] ?? '') === 'document') {
                    $pdf = (string) ($parametro['document']['filename'] ?? 'Documento.pdf');

                    continue;
                }

                if ($tipo === 'body' && isset($parametro['text'])) {
                    $body[(string) ($parametro['parameter_name'] ?? $orden)] = (string) $parametro['text'];
                    $body[(string) $orden] ??= (string) $parametro['text'];
                    $orden++;
                }
            }
        }

        return ['body' => $body, 'pdf' => $pdf];
    }

    /** «Hola {{nombre_destinatario}}» → «Hola María». Una variable sin dato queda como estaba. */
    private static function llenar(string $texto, array $datos): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', fn (array $v): string => $datos[$v[1]] ?? $v[0], $texto);
    }
}
