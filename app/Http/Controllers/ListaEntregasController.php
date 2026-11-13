<?php

namespace App\Http\Controllers;

use App\Services\ListaEntregas;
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

        $respuesta = ListaEntregas::pdf($fecha, is_string($repartidor) ? $repartidor : null)
            ->stream(ListaEntregas::nombreArchivo($fecha));

        // Lleva nombres, celulares y direcciones de clientes: el navegador no lo guarda
        $respuesta->setPrivate();
        $respuesta->headers->addCacheControlDirective('no-store');

        return $respuesta;
    }
}
