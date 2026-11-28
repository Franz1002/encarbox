<?php

namespace App\Http\Controllers;

use App\Services\QrCobro;
use App\Support\Permisos;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Muestra o descarga el QR de cobro vigente.
 * La ruta está dentro del panel: solo responde a quien inició sesión.
 */
class QrCobroController extends Controller
{
    public function __invoke(Request $request): BinaryFileResponse
    {
        // Lo ven administradores y caja (para cobrar y en "QR de cobro") y quien reparte: desde el 28 de noviembre se
        // cobra también en la puerta, y el cliente lo escanea del celular del repartidor (Entregar paquete). Es el mismo
        // QR que el sistema le manda a cualquier cliente
        abort_unless(Permisos::puede(Permisos::COBRAR) || Permisos::puede(Permisos::VER_AJUSTES) || Permisos::puede(Permisos::REPARTIR), 403);

        $qr = QrCobro::datos();

        abort_if($qr === null, 404);

        $ruta = QrCobro::ruta();

        if ($request->boolean('descargar')) {
            return response()->download($ruta, QrCobro::nombreDescarga(), ['Content-Type' => $qr['mime']]);
        }

        $respuesta = response()->file($ruta, [
            'Content-Type' => $qr['mime'],
            'X-Content-Type-Options' => 'nosniff',
        ]);

        // La dirección cambia con cada QR nuevo (?v=), así que el navegador puede guardarla un rato
        $respuesta->setPrivate();
        $respuesta->setMaxAge(3600);

        return $respuesta;
    }
}
