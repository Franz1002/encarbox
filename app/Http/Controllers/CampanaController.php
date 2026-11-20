<?php

namespace App\Http\Controllers;

use App\Services\Avisos\AvisosPanel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * La campana del panel, desde la página (public/js/campana.js): cada página abierta de quien cobra pregunta, cada 20
 * segundos, qué hay de nuevo desde la última vez. Antes de contestar se apaga lo que alguien ya atendió, así el número
 * queda al día (App\Services\Avisos\AvisosPanel). Solo lee lo de quien pregunta.
 */
class CampanaController extends Controller
{
    /** De vez en cuando, al contestar, se borran los avisos viejos: no hace falta una tarea programada. */
    private const UNA_DE_CADA = 50;

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(AvisosPanel::puedeVer($request->user()), 403);

        $desde = null;
        $pedido = $request->query('desde');

        if (is_string($pedido) && $pedido !== '' && strlen($pedido) <= 40) {
            try {
                // En la hora del sistema, como se guardan los avisos
                $desde = Carbon::parse($pedido)->setTimezone(config('app.timezone'));
            } catch (Throwable) {
                $desde = null;
            }
        }

        if (random_int(1, self::UNA_DE_CADA) === 1) {
            AvisosPanel::olvidarViejos();
        }

        return response()
            ->json(AvisosPanel::paraLaPagina($request->user(), $desde))
            ->header('Cache-Control', 'no-store');
    }
}
