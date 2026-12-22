<?php

namespace App\Http\Controllers;

use App\Models\Acceso;
use App\Models\Package;
use App\Models\Vendedor;
use App\Services\ClientesDelVendedor;
use App\Services\EnlaceVendedor;
use App\Services\LogoVendedor;
use App\Services\PaqueteDelVendedor;
use App\Services\PedidosVendedor;
use App\Services\PedirRecojo;
use App\Services\ReporteVendedora;
use App\Services\SolicitudesPaquete;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * La página privada de un vendedor, sin cuenta: encarbox.org/v/… (App\Services\EnlaceVendedor). El enlace es la
 * llave: 20 letras y números al azar, que nadie adivina probando. Cada visita va al registro de accesos, una vez
 * cada 10 minutos por conexión (volver a cargar la página no es abrirla de nuevo), y también cada enlace que no
 * existe. El personal que la mira con la sesión del panel abierta no cuenta.
 */
class VendedorController extends Controller
{
    /** Cada cuántos minutos se anota de nuevo la visita de una misma conexión. */
    private const MINUTOS_ENTRE_VISITAS = 10;

    public function pagina(Request $request, string $enlace): Response
    {
        $vendedor = Vendedor::query()->where('enlace', $enlace)->first();
        $delPanel = auth()->check();

        if ($vendedor === null) {
            if (! $delPanel) {
                Acceso::anotar('vendedor_fallido');
            }

            // Un enlace viejo (se cambió) o mal copiado: se explica, sin decir de quién era
            return $this->privada(response()->view('publico.vendedor', ['vendedor' => null], 404));
        }

        if (! $delPanel && Cache::add('vendedor-visita:' . $vendedor->getKey() . ':' . $request->ip(), true, now()->addMinutes(self::MINUTOS_ENTRE_VISITAS))) {
            Acceso::anotar('vendedor', detalle: 'Enlace de ' . $vendedor->nombre);
        }

        $paquetes = EnlaceVendedor::paquetes($vendedor);
        PedidosVendedor::olvidarViejosAVeces();

        // «Ver meses anteriores» (21 de diciembre): con ?mes=2026-10, la lista de «Mis paquetes» es la de ese mes. Las
        // cuentas de arriba y las pestañas siguen siendo las de ahora.
        $mesElegido = EnlaceVendedor::mesElegido($vendedor, $request->query('mes'));

        $delMes = $mesElegido ? EnlaceVendedor::paquetesDelMes($vendedor, $mesElegido) : null;

        $delReporte = EnlaceVendedor::mesElegido($vendedor, $request->query('reporte')) ?? ReporteVendedora::mesInicial($vendedor);

        return $this->privada(response()->view('publico.vendedor', [
            'vendedor' => $vendedor,
            // Si a cada cliente le llegó nuestro aviso (App\Services\PaqueteDelVendedor), de los que todavía esperan
            'avisos' => PaqueteDelVendedor::avisos(($delMes ?? $paquetes)->where('estado', 'pendiente')),
            'paquetes' => $paquetes,
            'resumen' => EnlaceVendedor::resumen($paquetes),
            'mesesAnteriores' => EnlaceVendedor::meses($vendedor),
            'mesElegido' => $mesElegido,
            'paquetesDelMes' => $delMes,
            // Arriba, lo que anota antes de traerlo (App\Services\PedidosVendedor)
            'pedidos' => PedidosVendedor::delVendedor($vendedor),
            'hayClientes' => ClientesDelVendedor::hay($vendedor),
            // Pedir que pasen por sus pedidos, o cómo va el que pidió (App\Services\PedirRecojo)
            'recojo' => PedirRecojo::paraSuPagina($vendedor),
            'diasRecojo' => PedirRecojo::dias(),
            // «Mi mes»: el reporte del que elija (?reporte=2026-11) o del último en que nos dejó algo
            'reporte' => $delReporte ? ReporteVendedora::de($vendedor, $delReporte) : null,
        ]));
    }

    /**
     * El detalle de uno de sus paquetes: solo la parte de adentro si la pide su página (public/js/vendedor-paquete.js), o
     * una página entera. Uno que no es suyo es igual que uno que no existe.
     */
    public function paquete(Request $request, string $enlace, string $codigo): Response
    {
        $vendedor = Vendedor::query()->where('enlace', $enlace)->first();

        if ($vendedor === null) {
            if (! auth()->check()) {
                Acceso::anotar('vendedor_fallido');
            }

            return $this->privada(response()->view('publico.vendedor', ['vendedor' => null], 404));
        }

        $paquete = PaqueteDelVendedor::buscar($vendedor, $codigo);

        if ($paquete === null) {
            return $this->privada(response('No encontramos ese paquete.', 404));
        }

        return $this->detalle($request, $vendedor, $paquete);
    }

    /**
     * «El celular está mal», «Quiero que me lo devuelvan» o cancelarlo (App\Services\SolicitudesPaquete): vuelve el detalle
     * con lo que pasó, en la ventana o en su propia página.
     */
    public function pedir(Request $request, string $enlace, string $codigo): Response|RedirectResponse
    {
        $vendedor = Vendedor::query()->where('enlace', $enlace)->first() ?? abort(404, 'Este enlace no funciona.');
        $paquete = PaqueteDelVendedor::buscar($vendedor, $codigo) ?? abort(404, 'No encontramos ese paquete.');
        $texto = fn (string $campo): string => is_string($valor = $request->input($campo)) ? $valor : '';
        $paso = ['mensaje' => null, 'error' => null, 'abierta' => null, 'celular' => mb_substr($texto('celular'), 0, 20)];

        if ($texto('cancelar') !== '') {
            SolicitudesPaquete::cancelar($vendedor, $paquete, $texto('cancelar'))
                ? $paso['mensaje'] = 'Listo, lo cancelamos.'
                : $paso['error'] = 'Ya no se puede cancelar: la oficina ya lo atendió.';
        } else {
            try {
                SolicitudesPaquete::pedir($vendedor, $paquete, $texto('tipo'), $texto('celular'), $texto('nota'));
                $paso['mensaje'] = 'Listo, se lo pedimos a la oficina.';
            } catch (InvalidArgumentException $e) {
                $paso = ['error' => $e->getMessage(), 'abierta' => $texto('tipo')] + $paso;
            }
        }

        return $request->ajax()
            ? $this->detalle($request, $vendedor, $paquete, $paso)
            : redirect()->route('vendedor.paquete', [$vendedor->enlace, $paquete->codigo])->with('solicitud', $paso);
    }

    /** @param  ?array{mensaje: ?string, error: ?string, abierta: ?string, celular: string}  $paso  lo que acaba de pedir */
    private function detalle(Request $request, Vendedor $vendedor, Package $paquete, ?array $paso = null): Response
    {
        $paso ??= $request->ajax() ? null : session('solicitud');

        return $this->privada(response()->view($request->ajax() ? 'publico.parciales.paquete-vendedor' : 'publico.vendedor-paquete', [
            'vendedor' => $vendedor,
            'paquete' => $paquete,
            'pasos' => PaqueteDelVendedor::pasos($paquete),
            'faltaAvisarle' => PaqueteDelVendedor::faltaAvisarle($paquete, PaqueteDelVendedor::avisos(collect([$paquete]))[$paquete->getKey()] ?? null),
            'recordarle' => PaqueteDelVendedor::recordarle($vendedor, $paquete),
            'compartir' => PaqueteDelVendedor::paraCompartir($vendedor, $paquete),
            'consultarnos' => PaqueteDelVendedor::consultarnos($vendedor, $paquete),
            'solicitudMensaje' => $paso['mensaje'] ?? null,
            'solicitudError' => $paso['error'] ?? null,
            'solicitudAbierta' => $paso['abierta'] ?? null,
            'solicitudCelular' => $paso['celular'] ?? '',
        ]))->header('Vary', 'X-Requested-With');
    }

    /** Los resultados del buscador de «Mis paquetes», para ponerlos en la página (public/js/vendedor-pagina.js). */
    public function buscar(Request $request, string $enlace): Response
    {
        $vendedor = Vendedor::query()->where('enlace', $enlace)->first();

        if ($vendedor === null) {
            if (! auth()->check()) {
                Acceso::anotar('vendedor_fallido');
            }

            return $this->privada(response('Este enlace no funciona.', 404));
        }

        $texto = $request->query('q');
        $texto = is_string($texto) ? trim($texto) : '';
        $resultado = PaqueteDelVendedor::buscarEnTodo($vendedor, $texto);

        return $this->privada($resultado === null
            ? response()->noContent()
            : response()->view('publico.parciales.buscar-vendedor', $resultado + [
                'vendedor' => $vendedor,
                'texto' => $texto,
                'avisos' => PaqueteDelVendedor::avisos($resultado['paquetes']->where('estado', 'pendiente')),
            ]));
    }

    /**
     * Su página como una app en el celular (27 de noviembre, a pedido de Franz): el manifiesto que lee el navegador para
     * instalarla. Abre en su enlace y solo dentro de él (scope), con su nombre (EnlaceVendedor::nombreDeLaApp) y el ícono
     * del cubo. Lleva el
     * enlace, así que va como la página: sin guardarse y sin buscadores. Un enlace que no existe se anota, como en la
     * página: no sirve para probar enlaces sin que quede en el registro.
     */
    public function manifiesto(string $enlace): JsonResponse
    {
        $vendedor = Vendedor::query()->where('enlace', $enlace)->first();

        if ($vendedor === null) {
            if (! auth()->check()) {
                Acceso::anotar('vendedor_fallido');
            }

            abort(404);
        }

        $inicio = $vendedor->url();
        $nombre = EnlaceVendedor::nombreDeLaApp($vendedor);

        $respuesta = response()->json([
            'id' => $inicio,
            'name' => $nombre['nombre'],
            'short_name' => $nombre['corto'],
            'description' => 'Sus paquetes en Encarbox: cómo van, sus pedidos por traer y sus recojos.',
            'lang' => 'es',
            'dir' => 'ltr',
            'start_url' => $inicio,
            'scope' => $inicio,
            'display' => 'standalone',
            'background_color' => '#001147',
            'theme_color' => '#001147',
            // Su logo, si lo tiene (2 de diciembre: App\Services\LogoVendedor); si no, el cubo de Encarbox
            'icons' => LogoVendedor::iconosDelManifiesto($vendedor),
        ], 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $respuesta->headers->set('Cache-Control', 'no-store, private');
        $respuesta->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $respuesta;
    }

    /**
     * Quién usa la app de su página (27 de noviembre, a pedido de Franz): la página avisa cuando el navegador la instala
     * («instalada») y cuando se abre desde el ícono («abierta»), y queda la última vez de cada una (EnlaceVendedor::app).
     * Una vez cada 10 minutos, como las visitas: abrirla y volver a abrirla no escribe de nuevo. El personal que la prueba
     * con su sesión del panel no cuenta. No va al registro de accesos: la visita ya se anota al abrir la página.
     */
    public function app(Request $request, string $enlace): Response
    {
        $vendedor = Vendedor::query()->where('enlace', $enlace)->first();

        if ($vendedor === null) {
            if (! auth()->check()) {
                Acceso::anotar('vendedor_fallido');
            }

            abort(404);
        }

        $columna = match ($request->input('evento')) {
            'instalada' => 'app_instalada_at',
            'abierta' => 'app_abierta_at',
            default => abort(422),
        };

        if (! auth()->check()) {
            Vendedor::query()
                ->whereKey($vendedor->getKey())
                ->where(fn ($q) => $q->whereNull($columna)->orWhere($columna, '<', now()->subMinutes(self::MINUTOS_ENTRE_VISITAS)))
                // Sin tocar updated_at: no es un cambio del vendedor
                ->toBase()
                ->update([$columna => now()]);
        }

        return response()->noContent();
    }

    /** Lo de un vendedor no queda guardado en el navegador ni en un buscador. */
    private function privada(Response $respuesta): Response
    {
        $respuesta->headers->set('Cache-Control', 'no-store, private');
        $respuesta->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $respuesta;
    }
}
