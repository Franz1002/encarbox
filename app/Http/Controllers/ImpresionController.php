<?php

namespace App\Http\Controllers;

use App\Models\Impresion;
use App\Services\ColaImpresion;
use App\Services\Contingencia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lo que usa la PC de la oficina (`php artisan impresion:atender`) para imprimir los tickets
 * del sistema cuando está en el hosting: pide lo que hay en espera y avisa cómo le fue.
 *
 * No hay sesión: se identifica con la clave IMPRESION_TOKEN, que solo conocen el hosting y esa PC.
 * Las respuestas llevan datos de clientes dentro de cada ticket.
 */
class ImpresionController extends Controller
{
    public function pendientes(Request $request): JsonResponse
    {
        $this->autorizar($request);

        $trabajos = ColaImpresion::pendientes()->map(fn (Impresion $impresion) => [
            'id' => $impresion->id,
            'descripcion' => $impresion->descripcion,
            'datos' => $impresion->datos,
        ]);

        // Recién con la respuesta armada: si el sistema falla (la PC recibe un error), no figura conectada en el panel. Con
        // lo que cuenta la PC (ImpresionAtender::paraElSistema): su nombre, su impresora y por qué hubo un corte
        ColaImpresion::anotarConsulta(array_filter(
            // y, desde el 23 de noviembre, cómo ve Windows la impresora (los w_…: ImpresionAtender::windowsParaElSistema)
            $request->only(['pc', 'impresora', 'primera', 'silencio', 'fallos', 'motivo', 'w_existe', 'w_sinconexion', 'w_problema', 'w_trabajos', 'w_espera', 'w_edad']),
            fn ($valor): bool => is_scalar($valor),
        ));

        return response()->json(['trabajos' => $trabajos->values()])
            ->header('Cache-Control', 'no-store');
    }

    public function resultado(Request $request, int $impresion): JsonResponse
    {
        $this->autorizar($request);

        $trabajo = Impresion::find($impresion);

        // Si ya no existe (se borró por antigua), no hay nada que anotar: la oficina deja de insistir
        if ($trabajo) {
            ColaImpresion::anotarResultado($trabajo, $request->boolean('impresa'), $request->input('error'));
        }

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }

    /**
     * La lista de los paquetes que esperan, para trabajar sin internet si se cae la conexión o el sistema
     * (App\Services\Contingencia). La PC de la oficina la guarda como una página que se abre sin internet.
     */
    public function contingencia(Request $request): JsonResponse
    {
        $this->autorizar($request);

        $lista = Contingencia::lista();
        Contingencia::anotarBajada();

        return response()->json($lista)->header('Cache-Control', 'no-store');
    }

    private function autorizar(Request $request): void
    {
        $clave = (string) config('encarbox.impresion_token');

        // Sin la cola encendida o sin clave, estas direcciones no existen
        abort_unless(ColaImpresion::activa() && $clave !== '', 404);

        // La clave viaja en dos encabezados: hay servidores que no le pasan "Authorization" a PHP
        $recibida = (string) ($request->bearerToken() ?: $request->header('X-Encarbox-Clave'));

        // Los dos rechazos se distinguen para que en la ventana de la oficina se sepa qué corregir
        abort_if($recibida === '', 403, 'La consulta llegó al sistema sin la clave.');

        if (! hash_equals($clave, $recibida)) {
            // Para que la página "Impresora" lo diga, en vez de mandar a revisar internet. Nunca la clave
            $pc = $request->input('pc');
            ColaImpresion::anotarClaveMala(is_string($pc) ? $pc : null, $request->userAgent());

            abort(403, 'La clave IMPRESION_TOKEN de esta PC no es la misma que la del sistema.');
        }
    }
}
