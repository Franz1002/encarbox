<?php

namespace App\Http\Controllers;

use App\Services\UbicacionEnVivo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Recibe la ubicación del celular de quien está en ruta (public/js/ubicacion-en-vivo.js),
 * desde cualquier pantalla de la app. La ruta está dentro del panel: solo responde a quien
 * inició sesión, y cada persona manda solo la suya.
 */
class UbicacionController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'exactitud' => ['nullable', 'numeric', 'min:0'],
        ]);

        $seguir = UbicacionEnVivo::guardar(
            (int) $request->user()->id,
            (float) $datos['lat'],
            (float) $datos['lng'],
            isset($datos['exactitud']) ? (float) $datos['exactitud'] : null,
        );

        // false: ya no le queda nada en ruta, y el celular deja de mandarla
        return response()->json(['seguir' => $seguir]);
    }
}
