<?php

namespace App\Http\Controllers;

use App\Models\Movimiento;
use App\Services\SalidasCaja;
use App\Support\Permisos;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * La foto del recibo de una salida de caja (App\Services\SalidasCaja): no está en la carpeta pública. La ve quien ve la
 * caja (Permisos::VER_CAJA), y solo de su sucursal: el movimiento se busca con el filtro del panel.
 */
class SalidaComprobanteController extends Controller
{
    public function __invoke(int $movimiento): BinaryFileResponse
    {
        abort_unless(Permisos::puede(Permisos::VER_CAJA), 403);

        $salida = Movimiento::query()->whereIn('tipo', Movimiento::SALIDAS)->findOrFail($movimiento);
        $ruta = (string) $salida->comprobante;

        // Solo un archivo de la carpeta de las salidas
        abort_unless($ruta !== '' && str_starts_with($ruta, SalidasCaja::CARPETA . '/') && ! str_contains($ruta, '..') && Storage::disk('local')->exists($ruta), 404);

        $respuesta = response()->file(Storage::disk('local')->path($ruta), ['X-Content-Type-Options' => 'nosniff']);
        // Un recibo: el navegador no lo guarda
        $respuesta->setPrivate();
        $respuesta->headers->addCacheControlDirective('no-store');

        return $respuesta;
    }
}
