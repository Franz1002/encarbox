<?php

namespace App\Http\Controllers;

use App\Models\Acceso;
use App\Models\Vendedor;
use App\Services\LogoVendedor;
use App\Services\PedidosTienda;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Lo que usa la tienda en línea (sistema aparte, en tienda.encarbox.org; mira "Tienda en línea"): traer a sus
 * vendedoras de aquí (buscar un vendedor, ponerse al día con los que ya trajo y bajar su logo) y, desde la etapa 3,
 * mandar sus pedidos confirmados como pedidos por traer (App\Services\PedidosTienda).
 *
 * No hay sesión: se identifica con la clave TIENDA_TOKEN, que solo conocen los dos sistemas. De los vendedores sale
 * solo el nombre, el celular y la versión del logo: el enlace privado (encarbox.org/v/…) y los paquetes de los
 * vendedores nunca salen de aquí. De los pedidos de la tienda, solo su estado, el número de su paquete y cómo va
 * (con las palabras del seguimiento).
 */
class TiendaApiController extends Controller
{
    /** Cuántos vendedores devuelve una búsqueda: es para elegir uno en una lista. */
    public const MAX_RESULTADOS = 20;

    /** Cuántos pide la tienda de una vez al ponerse al día. */
    public const MAX_IDS = 200;

    public function buscar(Request $request): JsonResponse
    {
        $this->autorizar($request);

        $texto = trim(Str::limit((string) $request->input('q'), 60, ''));
        $digitos = (string) preg_replace('/\D+/', '', $texto);

        // Con menos de 2 letras saldría media lista
        if (mb_strlen($texto) < 2) {
            return $this->json([]);
        }

        $vendedores = Vendedor::query()
            ->where(function ($consulta) use ($texto, $digitos) {
                $consulta->where('nombre', 'like', '%' . addcslashes($texto, '%_\\') . '%');
                // El celular se guarda +591…: buscar por sus dígitos encuentra «7123 4567» y «71234567»
                if (strlen($digitos) >= 4) {
                    $consulta->orWhere('telefono', 'like', '%' . $digitos . '%');
                }
            })
            ->orderBy('nombre')
            ->limit(self::MAX_RESULTADOS)
            ->get();

        return $this->json($vendedores->map(fn (Vendedor $vendedor) => $this->datos($vendedor))->all());
    }

    /** Los vendedores que la tienda ya trajo, por su número, para ponerse al día. Los que no existen, no vienen. */
    public function vendedores(Request $request): JsonResponse
    {
        $this->autorizar($request);

        $ids = collect((array) $request->input('ids', []))
            ->filter(fn ($id) => is_int($id) || (is_string($id) && ctype_digit($id)))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->take(self::MAX_IDS)
            ->values();

        $vendedores = $ids->isEmpty() ? collect() : Vendedor::query()->whereIn('id', $ids)->orderBy('id')->get();

        return $this->json($vendedores->map(fn (Vendedor $vendedor) => $this->datos($vendedor))->all());
    }

    /** Su logo, el ícono cuadrado de 512 (LogoVendedor). Sin logo, 404. */
    public function logo(Request $request, int $vendedor): BinaryFileResponse
    {
        // Primero la clave: sin ella no se sabe ni qué números existen
        $this->autorizar($request);

        $archivo = ($encontrado = Vendedor::find($vendedor)) ? LogoVendedor::archivo($encontrado, 'icono-512') : null;
        abort_if($archivo === null, 404);

        return response()->file($archivo, ['Content-Type' => 'image/png', 'Cache-Control' => 'no-store']);
    }

    /** Un pedido confirmado en la tienda: queda por traer (o se pone al día, si ya estaba). 422 con lo que falta. */
    public function pedido(Request $request): JsonResponse
    {
        $this->autorizar($request);

        [$estado, $errores] = PedidosTienda::anotar($request->only([
            'numero', 'cliente_nombre', 'cliente_celular', 'que_es', 'remitente_nombre', 'remitente_telefono', 'entrega', 'direccion',
        ]));

        return $errores !== []
            ? response()->json(['errores' => $errores], 422)->header('Cache-Control', 'no-store')
            : response()->json(['pedido' => $estado])->header('Cache-Control', 'no-store');
    }

    /** Un pedido cancelado en la tienda: se quita si sigue por traer; si ya se registró, dice su paquete. */
    public function quitarPedido(Request $request): JsonResponse
    {
        $this->autorizar($request);

        return response()->json(['pedido' => PedidosTienda::quitar($request->input('numero'))])->header('Cache-Control', 'no-store');
    }

    /** Cómo van sus pedidos (hasta 200 números de la tienda), para ponerse al día. */
    public function estadosPedidos(Request $request): JsonResponse
    {
        $this->autorizar($request);

        return response()->json(['pedidos' => PedidosTienda::estados($request->input('numeros'))])->header('Cache-Control', 'no-store');
    }

    /** @return array{id: int, nombre: string, telefono: string, logo: ?string, actualizado: ?string} */
    private function datos(Vendedor $vendedor): array
    {
        return [
            'id' => $vendedor->id,
            'nombre' => $vendedor->nombre,
            'telefono' => $vendedor->telefono,
            // La versión del logo: si cambia, la tienda lo vuelve a bajar
            'logo' => LogoVendedor::tiene($vendedor) ? (string) $vendedor->logo : null,
            'actualizado' => $vendedor->updated_at?->toAtomString(),
        ];
    }

    private function json(array $vendedores): JsonResponse
    {
        return response()->json(['vendedores' => array_values($vendedores)])->header('Cache-Control', 'no-store');
    }

    private function autorizar(Request $request): void
    {
        $clave = (string) config('encarbox.tienda_token');

        // Sin clave en el .env, estas direcciones no existen
        abort_if($clave === '', 404);

        // La clave viaja en dos encabezados, como en la impresión: hay servidores que no le pasan "Authorization" a PHP
        $recibida = (string) ($request->bearerToken() ?: $request->header('X-Encarbox-Clave'));

        abort_if($recibida === '', 403, 'La consulta llegó sin la clave.');

        if (! hash_equals($clave, $recibida)) {
            // Al registro de accesos, como sospechoso. Nunca la clave
            Acceso::anotar('tienda_clave', detalle: 'Desde ' . Str::limit((string) $request->userAgent(), 120));

            abort(403, 'La clave no es la del sistema.');
        }
    }
}
