<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappMensaje;

class ProcesadorWebhook
{
    /** Los estados solo avanzan: un "leído" no vuelve a "entregado". */
    private const ORDEN = ['sent' => 1, 'delivered' => 2, 'read' => 3];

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

        WhatsappMensaje::firstOrCreate(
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