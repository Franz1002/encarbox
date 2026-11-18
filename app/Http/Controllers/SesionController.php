<?php

namespace App\Http\Controllers;

use App\Services\SesionInactiva;
use App\Services\UbicacionEnVivo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Lo que la página le cuenta al servidor sobre el uso del sistema (public/js/sesion-inactiva.js). */
class SesionController extends Controller
{
    /** La persona tocó o escribió algo. La página lo manda como mucho una vez por minuto. */
    public function uso(): JsonResponse
    {
        SesionInactiva::marcar();

        return response()->json(['seguir' => true]);
    }

    /** La página lleva 30 minutos sin uso: se cierra la sesión, salvo que la persona esté en ruta. */
    public function inactiva(Request $request): JsonResponse
    {
        if (UbicacionEnVivo::estaEnRuta((int) $request->user()?->getKey())) {
            SesionInactiva::marcar();

            return response()->json(['seguir' => true]);
        }

        SesionInactiva::cerrar($request);

        return response()->json(['seguir' => false, 'inicio' => SesionInactiva::urlInicio()]);
    }
}
