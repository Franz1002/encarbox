<?php

namespace App\Http\Middleware;

use App\Support\Demo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeceras de seguridad en todas las respuestas (plan de seguridad del 17 de noviembre de 2026).
 *
 * - Ningún otro sitio puede mostrar el panel dentro de un marco: con un marco invisible encima de un
 *   botón, alguien podría hacer que el personal pulse algo sin saberlo.
 * - El navegador no adivina el tipo de un archivo: un comprobante se trata como lo que dice ser.
 * - Con HTTPS, el navegador recuerda por 180 días que encarbox.org va solo por HTTPS (HSTS).
 * - Las páginas solo pueden pedir la cámara y la ubicación para sí mismas; el micrófono, los pagos y el USB, nunca.
 * - Al abrir un enlace de afuera (WhatsApp, Google Maps), el otro sitio sabe que se viene de encarbox.org,
 *   pero no de qué pantalla.
 */
class CabecerasSeguridad
{
    /** 180 días. */
    public const HSTS_SEGUNDOS = 15552000;

    public const PERMISOS = 'camera=(self), microphone=(), geolocation=(self), payment=(), usb=()';

    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);

        // PHP agrega "X-Powered-By: PHP/8.3…": le diría a un atacante qué versión probar
        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        $cabeceras = $respuesta->headers;
        $cabeceras->set('X-Content-Type-Options', 'nosniff');
        $cabeceras->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // La demo (demo.encarbox.org) no va a los buscadores: el sitio de verdad es encarbox.org
        if (Demo::activo()) {
            $cabeceras->set('X-Robots-Tag', 'noindex, nofollow');
        }

        // Sin HTTPS (la laptop o la oficina con artisan serve) el navegador la ignoraría
        if ($request->isSecure()) {
            $cabeceras->set('Strict-Transport-Security', 'max-age=' . self::HSTS_SEGUNDOS);
        }

        // Lo de los marcos y los permisos es para las páginas. Un PDF o una imagen va sin eso: el visor de
        // PDF del navegador arma sus propios marcos y no hay que estorbarle.
        if (str_starts_with(strtolower((string) $cabeceras->get('Content-Type')), 'text/html')) {
            $cabeceras->set('X-Frame-Options', 'SAMEORIGIN');
            $cabeceras->set('Permissions-Policy', self::PERMISOS);
        }

        return $respuesta;
    }
}
