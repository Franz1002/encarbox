<?php

namespace App\Http\Controllers;

use App\Models\Package;
use App\Services\ComprobantePago;
use App\Services\WhatsApp\CloudApi;
use App\Support\Permisos;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Muestra el comprobante de pago que envió el cliente por WhatsApp.
 * La ruta está dentro del panel: solo responde a quien inició sesión.
 */
class ComprobanteController extends Controller
{
    public function __invoke(int $paquete, CloudApi $api): BinaryFileResponse
    {
        // Un dato de pago de un cliente: lo ve quien confirma pagos (administradores y caja)
        abort_unless(Permisos::puede(Permisos::COBRAR), 403);

        $archivo = ComprobantePago::archivo(Package::findOrFail($paquete), $api);

        abort_if($archivo === null, 404, 'El comprobante todavía no se pudo bajar de WhatsApp. Míralo en el chat del cliente.');

        $respuesta = response()->file($archivo['ruta'], [
            'Content-Type' => $archivo['mime'],
            'Content-Disposition' => 'inline; filename="' . $archivo['nombre'] . '"',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        // Es un dato de pago de un cliente: el navegador no lo guarda
        $respuesta->setPrivate();
        $respuesta->headers->addCacheControlDirective('no-store');

        return $respuesta;
    }
}
