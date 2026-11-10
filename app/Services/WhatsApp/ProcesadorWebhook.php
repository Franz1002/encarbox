<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappMensaje;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcesadorWebhook
{
    /** Los estados solo avanzan: un "leído" no vuelve a "entregado". */
    private const ORDEN = ['sent' => 1, 'delivered' => 2, 'read' => 3];

    /** Tipos de mensaje que reciben la respuesta automática (los botones se manejan aparte). */
    private const RESPONDER_A = ['text', 'image', 'audio', 'video', 'document', 'sticker'];

    public function __construct(private CloudApi $api)
    {
    }

    public function procesar(array $datos): void
    {
        foreach ($datos['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $cambio) {
                if (($cambio['field'] ?? null) !== 'messages') {
                    continue;
                }

                $valor = $cambio['value'] ?? [];

                foreach ($valor['messages'] ?? [] as $mensaje) {
                    $this->mensajeEntrante($mensaje);
                }

                foreach ($valor['statuses'] ?? [] as $estado) {
                    $this->actualizarEstado($estado);
                }
            }
        }
    }

    private function mensajeEntrante(array $m): void
    {
        if (empty($m['id'])) {
            return;
        }

        $tipo = $m['type'] ?? 'desconocido';

        $contenido = match ($tipo) {
            'text'        => $m['text']['body'] ?? null,
            'button'      => $m['button']['text'] ?? null,
            'interactive' => $m['interactive']['button_reply']['title']
                ?? $m['interactive']['list_reply']['title']
                ?? null,
            'location'    => isset($m['location'])
                ? $m['location']['latitude'] . ',' . $m['location']['longitude']
                : null,
            default       => null,
        };

        $registro = WhatsappMensaje::firstOrCreate(
            ['wamid' => $m['id']],
            [
                'direccion' => 'entrante',
                'telefono'  => $m['from'] ?? '',
                'user_id'   => $m['from_user_id'] ?? null,
                'tipo'      => $tipo,
                'contenido' => $contenido,
                'estado'    => 'recibido',
                'payload'   => $m,
            ],
        );

        // Meta a veces repite el mismo aviso: solo respondemos la primera vez
        if ($registro->wasRecentlyCreated && in_array($tipo, self::RESPONDER_A, true)) {
            $this->responderAutomatico($registro->telefono);
        }
    }

    /** Indica el número de consultas, como máximo una vez cada 24 horas por cliente. */
    private function responderAutomatico(string $telefono): void
    {
        $texto = (string) config('encarbox.whatsapp_respuesta_automatica');

        if ($telefono === '' || $texto === '') {
            return;
        }

        $yaRespondido = WhatsappMensaje::where('direccion', 'saliente')
            ->where('telefono', $telefono)
            ->where('contenido', $texto)
            ->where('created_at', '>=', now()->subDay())
            ->exists();

        if ($yaRespondido) {
            return;
        }

        try {
            $this->api->enviarTexto($telefono, $texto);
        } catch (Throwable $e) {
            Log::warning('WhatsApp respuesta automática: ' . $e->getMessage());
        }
    }

    private function actualizarEstado(array $s): void
    {
        $mensaje = WhatsappMensaje::where('wamid', $s['id'] ?? '')->first();

        if (! $mensaje) {
            return;
        }

        $nuevo = $s['status'] ?? null;

        if ($nuevo === 'failed') {
            $error = $s['errors'][0] ?? [];

            $mensaje->update([
                'estado' => 'failed',
                'error'  => trim(($error['title'] ?? '') . ' ' . ($error['error_data']['details'] ?? '')),
            ]);

            return;
        }

        if (isset(self::ORDEN[$nuevo]) && self::ORDEN[$nuevo] > (self::ORDEN[$mensaje->estado] ?? 0)) {
            $mensaje->update(['estado' => $nuevo]);
        }
    }
}