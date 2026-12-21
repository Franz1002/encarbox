<?php

namespace App\Http\Controllers;

use App\Models\Incidencia;
use App\Services\Incidencias;
use App\Support\Permisos;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Muestra una foto de una incidencia (App\Services\Incidencias). La ruta está dentro del panel: solo responde a quien
 * inició sesión, y de ellos, a quien ve la lista de Incidencias (administradores y caja).
 */
class IncidenciaFotoController extends Controller
{
    public function __invoke(int $incidencia, int $foto): BinaryFileResponse
    {
        abort_unless(Permisos::puede(Permisos::VER_INCIDENCIAS), 403);

        // Solo de una incidencia de su sucursal (V4, parte 4b): como en la lista de Incidencias, por su paquete
        $registro = Incidencia::query()
            ->when(\App\Services\Sucursales::filtro() !== null, fn ($q) => $q->whereHas('paquete'))
            ->findOrFail($incidencia);

        $ruta = Incidencias::rutaFoto($registro, $foto);

        abort_if($ruta === null, 404, 'Esa foto ya no está.');

        $extension = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));
        $mime = array_search($extension, Incidencias::TIPOS_FOTO, true) ?: 'image/jpeg';

        $respuesta = response()->file($ruta, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="incidencia-' . $incidencia . '-foto-' . $foto . '.' . $extension . '"',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        // Es la foto del paquete de un cliente: el navegador no la guarda
        $respuesta->setPrivate();
        $respuesta->headers->addCacheControlDirective('no-store');

        return $respuesta;
    }
}
