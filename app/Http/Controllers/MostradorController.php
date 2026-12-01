<?php

namespace App\Http\Controllers;

use App\Services\PantallaMostrador;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * La pantalla de la tablet del mostrador (App\Services\PantallaMostrador): encarbox.org/mostrador. Sin sesión ni datos
 * de nadie, sin buscadores y sin guardarse en el navegador (cada vez, la de ahora).
 */
class MostradorController extends Controller
{
    public function pantalla(): Response
    {
        return response()
            ->view('publico.mostrador', [
                'diapositivas' => PantallaMostrador::diapositivas(),
                'version' => PantallaMostrador::version(),
            ])
            ->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** Lo que la tablet pregunta cada tanto: si cambió, se vuelve a cargar sola. */
    public function version(): JsonResponse
    {
        return response()
            ->json(['version' => PantallaMostrador::version()])
            ->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Para tenerla como una app en la tablet: abre en pantalla completa, sin la barra del navegador, y sigue así
     * cuando se vuelve a cargar sola (la pantalla completa de una pestaña se pierde al recargar).
     */
    public function manifiesto(): JsonResponse
    {
        return response()
            ->json([
                'name' => 'Encarbox · Mostrador',
                'short_name' => 'Mostrador',
                'description' => 'La pantalla de la tablet del mostrador de Encarbox.',
                'lang' => 'es',
                'start_url' => route('mostrador', [], false),
                'scope' => route('mostrador', [], false),
                'display' => 'fullscreen',
                'orientation' => 'any',
                'background_color' => '#001147',
                'theme_color' => '#001147',
                'icons' => [
                    ['src' => asset('img/pwa/icono-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                    ['src' => asset('img/pwa/icono-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                    ['src' => asset('img/pwa/icono-maskable-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
                ],
            ], 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
