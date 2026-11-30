<?php

namespace App\Http\Controllers;

use App\Services\VisitasSitio;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Lo que manda una página del sitio cuando se ve (public/js/visitas-sitio.js): su ficha. La anota el contador de
 * visitas (App\Services\VisitasSitio). Responde siempre igual y sin nada: la página no necesita saber si contó.
 */
class VisitaController extends Controller
{
    public function __invoke(Request $request): Response
    {
        VisitasSitio::anotar($request);

        return response()->noContent();
    }
}
