<?php

namespace App\Http\Controllers;

use App\Models\Package;
use App\Services\ComprobanteRemitente;
use Illuminate\Http\Response;

/**
 * Muestra el comprobante del remitente: el PDF de un recibo con todos sus paquetes.
 * La ruta está dentro del panel: solo responde a quien inició sesión.
 */
class ComprobanteRemitenteController extends Controller
{
    public function __invoke(int $paquete): Response
    {
        $paquetes = ComprobanteRemitente::paquetes(Package::findOrFail($paquete));

        $respuesta = ComprobanteRemitente::pdf($paquetes)
            ->stream(ComprobanteRemitente::nombreArchivo($paquetes->first()));

        // Lleva nombres y celulares de clientes: el navegador no lo guarda
        $respuesta->setPrivate();
        $respuesta->headers->addCacheControlDirective('no-store');

        return $respuesta;
    }
}
