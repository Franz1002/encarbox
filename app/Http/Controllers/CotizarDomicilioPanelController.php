<?php

namespace App\Http\Controllers;

use App\Models\Package;
use App\Services\CotizarDomicilio;
use App\Support\Permisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * El precio del domicilio hasta el punto que marca el personal al enviar un paquete a domicilio a mano
 * (App\Services\DomicilioAMano, 23 de diciembre). Con el domicilio y el almacenaje por separado, para prellenar el monto.
 */
class CotizarDomicilioPanelController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(Permisos::puede(Permisos::COBRAR), 403);

        $paquete = Package::query()->findOrFail((int) $request->input('paquete'));
        $lat = filter_var($request->input('lat'), FILTER_VALIDATE_FLOAT);
        $lng = filter_var($request->input('lng'), FILTER_VALIDATE_FLOAT);

        if ($lat === false || $lng === false) {
            return response()->json(['zona' => 'fuera'], 422);
        }

        return response()->json(CotizarDomicilio::paraElPanel($paquete, (float) $lat, (float) $lng))
            ->header('Cache-Control', 'no-store, private');
    }
}
