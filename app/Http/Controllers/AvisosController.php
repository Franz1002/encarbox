<?php

namespace App\Http\Controllers;

use App\Services\Avisos\AvisosCelular;
use App\Services\Avisos\WebPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Los avisos al celular desde el navegador (public/js/avisos-celular.js): activarlos en este equipo (o ponerlos al
 * día), quitarlos y mandar uno de prueba. Las rutas están dentro del panel: solo responden a quien inició sesión, y
 * los activan solo quienes cobran (App\Services\Avisos\AvisosCelular::puedeRecibir).
 */
class AvisosController extends Controller
{
    /** Activa los avisos en este navegador, o los pone al día (la página lo hace sola una vez por día). */
    public function guardar(Request $request): JsonResponse
    {
        abort_unless(AvisosCelular::puedeRecibir($request->user()), 403);

        $datos = $this->suscripcion($request);

        AvisosCelular::guardar($request->user(), $datos['endpoint'], $datos['p256dh'], $datos['auth'], $request->userAgent());

        return response()->json(['ok' => true]);
    }

    /** "Desactivar en este celular". Puede hacerlo cualquiera que tenga el navegador en la mano, con o sin permiso. */
    public function quitar(Request $request): JsonResponse
    {
        $datos = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);

        AvisosCelular::quitar($datos['endpoint']);

        return response()->json(['ok' => true]);
    }

    /** "Enviar un aviso de prueba" a este navegador. */
    public function probar(Request $request): JsonResponse
    {
        abort_unless(AvisosCelular::puedeRecibir($request->user()), 403);

        $datos = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);

        // quitado: este navegador ya no recibe avisos (la página lo apaga y ofrece activarlos de nuevo)
        return response()->json(AvisosCelular::probar($request->user(), $datos['endpoint']));
    }

    /**
     * Lo que da el navegador al activar los avisos (PushSubscription.toJSON()): la dirección del servicio de avisos y
     * las claves. Solo se acepta una dirección de un servicio de avisos de verdad (WebPush::servicioPermitido).
     *
     * @return array{endpoint: string, p256dh: string, auth: string}
     */
    private function suscripcion(Request $request): array
    {
        $datos = $request->validate([
            'endpoint' => ['required', 'string', 'max:2000', 'starts_with:https://'],
            'keys.p256dh' => ['required', 'string', 'max:120'],
            'keys.auth' => ['required', 'string', 'max:40'],
        ]);

        abort_unless(WebPush::servicioPermitido($datos['endpoint']), 422, 'Esa dirección no es de un servicio de avisos.');
        abort_unless(WebPush::clavesDelNavegadorValidas($datos['keys']['p256dh'], $datos['keys']['auth']), 422, 'Las claves del navegador no son válidas.');

        return ['endpoint' => $datos['endpoint'], 'p256dh' => $datos['keys']['p256dh'], 'auth' => $datos['keys']['auth']];
    }
}
