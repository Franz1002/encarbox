<?php

namespace App\Http\Controllers;

use App\Services\UsoMapas;
use Illuminate\Http\JsonResponse;

/**
 * La página avisa aquí cada vez que el mapa de Mapbox se abre en una pantalla: es lo que Mapbox
 * cuenta como una "carga". Solo suma uno al contador del día (App\Services\UsoMapas).
 */
class CargaMapaController extends Controller
{
    public function __invoke(): JsonResponse
    {
        UsoMapas::sumar(UsoMapas::MAPBOX);

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }
}
