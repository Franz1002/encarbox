<?php

namespace App\Http\Middleware;

use App\Services\VisitasSitio;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * El contador de visitas del sitio (App\Services\VisitasSitio): a cada página del sitio que se cuenta le agrega, al
 * final, el guion que avisa cuando se ve (public/js/visitas-sitio.js). Se decide con la respuesta ya armada: así una
 * página que no salió bien (el enlace de un vendedor que no existe da 404 con el diseño del sitio) no se cuenta.
 * Puesto en el grupo «web» (bootstrap/app.php); el panel no pasa por ahí. Nunca rompe la página: si algo falla, la
 * entrega sin el guion.
 */
class ContarVisitas
{
    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);

        try {
            if (VisitasSitio::seCuenta($request, $respuesta) && is_string($html = $respuesta->getContent())) {
                $fin = strripos($html, '</body>');

                if ($fin !== false) {
                    $guion = view('publico.parciales.contar-visita', ['ficha' => VisitasSitio::ficha($request)])->render();
                    $respuesta->setContent(substr($html, 0, $fin) . $guion . substr($html, $fin));
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $respuesta;
    }
}
