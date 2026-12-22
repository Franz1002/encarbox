<?php

namespace App\Http\Controllers;

use App\Services\CotizarDomicilio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * El precio del domicilio hasta el punto que marca quien mira la página de Tarifas (22 de diciembre, a pedido de Franz).
 * La abre cualquiera, sin un paquete: no muestra nada de nadie ni guarda el lugar.
 */
class CotizarSitioController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $lat = filter_var($request->input('lat'), FILTER_VALIDATE_FLOAT);
        $lng = filter_var($request->input('lng'), FILTER_VALIDATE_FLOAT);

        if ($lat === false || $lng === false) {
            return response()->json(['zona' => 'fuera'], 422);
        }

        return response()->json(CotizarDomicilio::paraElSitio((float) $lat, (float) $lng))
            ->header('Cache-Control', 'no-store, private');
    }
}
