<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WhatsappWebhookController extends Controller
{
    /** Meta llama a este GET una sola vez, al configurar el webhook, para comprobar que es nuestro. */
    public function verificar(Request $request)
    {
        $token = (string) config('services.whatsapp.verify_token');

        if ($request->query('hub_mode') === 'subscribe'
            && $token !== ''
            && hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200)
                ->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /** Meta envía aquí los estados (entregado, leído) y los mensajes que escriben los clientes. */
    public function recibir(Request $request)
    {
        $secreto = (string) config('services.whatsapp.app_secret');
        $esperada = 'sha256=' . hash_hmac('sha256', $request->getContent(), $secreto);

        if ($secreto === '' || ! hash_equals($esperada, (string) $request->header('X-Hub-Signature-256'))) {
            Log::warning('WhatsApp webhook: firma inválida');

            return response('Invalid signature', 401);
        }

        Log::info('WhatsApp webhook', $request->json()->all());

        return response('EVENT_RECEIVED', 200);
    }
}