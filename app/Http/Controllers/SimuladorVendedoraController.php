<?php

namespace App\Http\Controllers;

use App\Services\PaqueteDelVendedor;
use App\Services\SimuladorVendedora;
use App\Support\Permisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * encarbox.org/simulador/vendedora: la página de una vendedora de ejemplo, para grabar videos
 * (App\Services\SimuladorVendedora). Como el simulador del chat, solo con la sesión de administradores y caja.
 */
class SimuladorVendedoraController extends Controller
{
    public function pantalla(): Response
    {
        return $this->mostrar(view('publico.vendedor', SimuladorVendedora::datos()));
    }

    /** El detalle de un paquete, que su página pide al tocarlo. Abierto suelto, vuelve a la lista. */
    public function paquete(Request $request, string $codigo): Response|RedirectResponse
    {
        $paquete = SimuladorVendedora::paquete($codigo) ?? abort(404);
        $vendedor = SimuladorVendedora::vendedor();

        if (! $request->ajax()) {
            return redirect()->route('simulador.vendedora');
        }

        return $this->mostrar(view('publico.parciales.paquete-vendedor', [
            'vendedor' => $vendedor,
            'paquete' => $paquete,
            'pasos' => SimuladorVendedora::pasos($paquete),
            'faltaAvisarle' => false,
            'recordarle' => PaqueteDelVendedor::recordarle($vendedor, $paquete),
            'compartir' => PaqueteDelVendedor::paraCompartir($vendedor, $paquete),
            'consultarnos' => PaqueteDelVendedor::consultarnos($vendedor, $paquete),
            'solicitudMensaje' => null,
            'solicitudError' => null,
            'solicitudAbierta' => null,
            'solicitudCelular' => '',
        ]));
    }

    public function buscar(Request $request): Response
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);
        $texto = is_string($request->query('q')) ? $request->query('q') : '';
        $resultado = SimuladorVendedora::buscar($texto);

        return $resultado === null
            ? response()->noContent()
            : $this->mostrar(view('publico.parciales.buscar-vendedor', $resultado + [
                'vendedor' => SimuladorVendedora::vendedor(),
                'texto' => $texto,
                'avisos' => [],
            ]));
    }

    /** Para abrirla sin la barra del navegador, como la app de una vendedora. Sin sesión: no lleva nada privado. */
    public function manifiesto(): JsonResponse
    {
        $aqui = route('simulador.vendedora', [], false);

        return response()
            ->json([
                'id' => $aqui,
                'name' => 'Vendedora de ejemplo · Encarbox',
                'short_name' => 'Vendedora',
                'description' => 'La página de una vendedora, de ejemplo, para grabar videos.',
                'lang' => 'es',
                'start_url' => $aqui,
                'scope' => $aqui,
                'display' => 'standalone',
                'orientation' => 'portrait',
                'background_color' => '#001147',
                'theme_color' => '#001147',
                'icons' => [
                    ['src' => asset('img/pwa/icono-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                    ['src' => asset('img/pwa/icono-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ],
            ], 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** La página de verdad arma sus direcciones con el enlace de la vendedora (/v/…): aquí llevan al simulador. */
    private function mostrar(View $vista): Response
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $html = str_replace(url('/v/' . SimuladorVendedora::ENLACE), route('simulador.vendedora'), $vista->render());

        return response($html)
            ->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
