<?php

namespace App\Http\Controllers;

use App\Services\SimuladorChat;
use App\Support\Permisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * El simulador del chat de WhatsApp para grabar videos (App\Services\SimuladorChat): encarbox.org/simulador. Solo para
 * el personal con su sesión (administradores y caja): no muestra datos de nadie, pero se ve como el chat de Encarbox, y
 * así nadie de afuera lo usa para armar una captura falsa.
 */
class SimuladorController extends Controller
{
    public function pantalla(): Response
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        return response()
            ->view('publico.simulador', ['guion' => SimuladorChat::guion()])
            ->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Para abrirlo como una app, sin la barra del navegador: así la grabación se ve como el celular de un cliente. Va
     * sin sesión porque el navegador pide el manifiesto sin cookies; no lleva nada privado.
     */
    public function manifiesto(): JsonResponse
    {
        return response()
            ->json([
                'name' => 'Chat de ejemplo · Encarbox',
                'short_name' => 'Chat de ejemplo',
                'description' => 'El chat de WhatsApp de Encarbox, de ejemplo, para grabar videos.',
                'lang' => 'es',
                'start_url' => route('simulador', [], false),
                'scope' => route('simulador', [], false),
                'display' => 'standalone',
                'orientation' => 'portrait',
                'background_color' => '#efeae2',
                'theme_color' => '#ffffff',
                'icons' => [
                    ['src' => asset('img/pwa/icono-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                    ['src' => asset('img/pwa/icono-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ],
            ], 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
