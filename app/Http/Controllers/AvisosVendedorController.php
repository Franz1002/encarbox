<?php

namespace App\Http\Controllers;

use App\Models\Acceso;
use App\Models\Vendedor;
use App\Services\Avisos\AvisosVendedor;
use App\Services\Avisos\WebPush;
use App\Support\Demo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Los avisos en el celular del vendedor (App\Services\Avisos\AvisosVendedor), desde la campanita de su página
 * (public/js/vendedor-avisos.js): activarlos, elegir cuáles y quitarlos. El enlace es la llave, como en su página: uno que
 * no existe da 404 y se anota en el registro de accesos.
 *
 * El personal que abre la página con su sesión del panel no los activa: le llegarían a su celular los avisos de un
 * vendedor (y le quitaría los de ese celular al vendedor de verdad).
 */
class AvisosVendedorController extends Controller
{
    /**
     * Activa los avisos en este celular, los pone al día (la página lo hace sola al abrirse) o cambia cuáles quiere
     * (tipos). Responde los que quedaron elegidos, para las casillas de la campanita.
     */
    public function guardar(Request $request, string $enlace): JsonResponse
    {
        $vendedor = $this->vendedor($enlace);

        abort_if(auth()->check(), 403, 'Con tu sesión del panel abierta no se activan los avisos de un vendedor: le llegarían a tu celular. Pruébalo en una ventana de incógnito.');

        $datos = $request->validate([
            'endpoint' => ['required', 'string', 'max:2000', 'starts_with:https://'],
            'keys.p256dh' => ['required', 'string', 'max:120'],
            'keys.auth' => ['required', 'string', 'max:40'],
            'tipos' => ['sometimes', 'array', 'max:' . count(AvisosVendedor::TIPOS)],
            'tipos.*' => ['string', Rule::in(array_keys(AvisosVendedor::TIPOS))],
            'activar' => ['sometimes', 'boolean'],
        ]);

        // Solo una dirección de un servicio de avisos de verdad: si no, cualquiera haría que el servidor le escriba a
        // cualquier lado
        abort_unless(WebPush::servicioPermitido($datos['endpoint']), 422, 'Esa dirección no es de un servicio de avisos.');
        abort_unless(WebPush::clavesDelNavegadorValidas($datos['keys']['p256dh'], $datos['keys']['auth']), 422, 'Las claves del navegador no son válidas.');

        $resultado = AvisosVendedor::guardar(
            $vendedor,
            $datos['endpoint'],
            $datos['keys']['p256dh'],
            $datos['keys']['auth'],
            $request->userAgent(),
            $request->has('tipos') ? array_values($datos['tipos'] ?? []) : null,
            (bool) ($datos['activar'] ?? false),
        );

        return $this->sinGuardar(response()->json(['ok' => true] + $resultado));
    }

    /** «Quitar los avisos de este celular». */
    public function quitar(Request $request, string $enlace): JsonResponse
    {
        $vendedor = $this->vendedor($enlace);
        $datos = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);

        AvisosVendedor::quitar($vendedor, $datos['endpoint']);

        return $this->sinGuardar(response()->json(['ok' => true]));
    }

    private function vendedor(string $enlace): Vendedor
    {
        // En la demo no hay avisos al vendedor: varias personas abren la página del mismo vendedor de ejemplo
        abort_if(Demo::activo(), 404);

        $vendedor = Vendedor::query()->where('enlace', $enlace)->first();

        if ($vendedor === null) {
            if (! auth()->check()) {
                Acceso::anotar('vendedor_fallido');
            }

            abort(404, 'Este enlace no funciona.');
        }

        return $vendedor;
    }

    /** Lo de un vendedor no queda guardado en el navegador ni en un buscador. */
    private function sinGuardar(JsonResponse $respuesta): JsonResponse
    {
        $respuesta->headers->set('Cache-Control', 'no-store, private');
        $respuesta->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $respuesta;
    }
}
