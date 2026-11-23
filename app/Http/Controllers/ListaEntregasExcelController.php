<?php

namespace App\Http\Controllers;

use App\Exports\ListaEntregasExport;
use App\Services\ListaEntregas;
use App\Support\Permisos;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * La lista de entregas a domicilio de un día, en Excel, con el día y el repartidor que están elegidos en el Mapa de
 * domicilios. Es de quienes ven los domicilios de todos (administradores y caja): el repartidor tiene su lista para
 * firmar en Mi ruta. La ruta está dentro del panel: solo responde a quien inició sesión.
 */
class ListaEntregasExcelController extends Controller
{
    public function __invoke(Request $request): BinaryFileResponse
    {
        abort_unless(Permisos::puede(Permisos::VER_DOMICILIOS), 403);

        $fecha = ListaEntregas::fecha($request->query('fecha'));
        $repartidor = $request->query('repartidor');

        $respuesta = Excel::download(
            new ListaEntregasExport($fecha, is_string($repartidor) ? $repartidor : null),
            'Encarbox-entregas-' . $fecha . '.xlsx',
        );

        // Lleva nombres, celulares y direcciones de clientes: el navegador no lo guarda
        $respuesta->setPrivate();
        $respuesta->headers->addCacheControlDirective('no-store');

        return $respuesta;
    }
}
