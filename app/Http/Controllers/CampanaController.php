<?php

namespace App\Http\Controllers;

use App\Services\Avisos\AvisosImpresora;
use App\Services\Avisos\AvisosPanel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * La campana del panel, desde la página (public/js/campana.js): cada página abierta de quien cobra pregunta, cada 20
 * segundos, qué tiene sin ver de los últimos minutos. Antes de contestar se apaga lo que alguien ya atendió, así el
 * número queda al día (App\Services\Avisos\AvisosPanel). Solo lee lo de quien pregunta. A quien ve la impresora, le
 * dice además cómo está, para el ícono de arriba, y revisa si se desconectó (App\Services\Avisos\AvisosImpresora).
 */
class CampanaController extends Controller
{
    /** De vez en cuando, al contestar, se borran los avisos viejos: no hace falta una tarea programada. */
    private const UNA_DE_CADA = 50;

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(AvisosPanel::puedeVer($request->user()), 403);

        if (random_int(1, self::UNA_DE_CADA) === 1) {
            AvisosPanel::olvidarViejos();
            // Y las fotos de etiquetas que no se registraron: se van al día siguiente, aunque nadie abra Registrar
            \App\Services\CapturaEtiquetas::olvidarViejas();
        }

        // Antes de armar la respuesta: si se desconectó, el aviso ya sale en esta
        AvisosImpresora::revisar();

        $respuesta = AvisosPanel::paraLaPagina($request->user());

        if (AvisosImpresora::puedeVer($request->user())) {
            $respuesta['impresora'] = AvisosImpresora::paraElIcono();
        }

        return response()
            ->json($respuesta)
            ->header('Cache-Control', 'no-store');
    }
}
