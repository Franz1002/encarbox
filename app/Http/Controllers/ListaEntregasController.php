<?php

namespace App\Http\Controllers;

use App\Services\ListaEntregas;
use App\Support\Permisos;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Muestra la lista de entregas a domicilio de un día, en PDF, para imprimir y hacer firmar.
 * Recibe el día y el repartidor que están elegidos en el mapa.
 * La ruta está dentro del panel: solo responde a quien inició sesión.
 */
class ListaEntregasController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $fecha = ListaEntregas::fecha($request->query('fecha'));
        $repartidor = $request->query('repartidor');

        // La saca quien ve los domicilios de todos (administradores y caja) o quien reparte. El repartidor,
        // solo la suya, pida la de quien pida: lleva nombres, celulares y direcciones de clientes
        if (! Permisos::puede(Permisos::VER_DOMICILIOS)) {
            abort_unless(Permisos::puede(Permisos::REPARTIR), 403);
            $repartidor = (string) auth()->id();
        }

        $respuesta = ListaEntregas::pdf($fecha, is_string($repartidor) ? $repartidor : null)
            ->stream(ListaEntregas::nombreArchivo($fecha));

        // Lleva nombres, celulares y direcciones de clientes: el navegador no lo guarda
        $respuesta->setPrivate();
        $respuesta->headers->addCacheControlDirective('no-store');

        return $respuesta;
    }
}
