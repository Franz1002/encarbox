<?php

namespace App\Http\Controllers;

use App\Models\Vendedor;
use App\Services\ClientesDelVendedor;
use App\Services\PedidosVendedor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Los pedidos que el vendedor anota en su página (encarbox.org/v/…/pedidos, App\Services\PedidosVendedor). El enlace es
 * la llave, como en su página: sin él, nada. Lo usa public/js/pedidos-vendedor.js, que espera JSON y actualiza la lista
 * sin recargar; sin JavaScript, los formularios igual funcionan y la página vuelve con lo que pasó.
 */
class PedidosVendedorController extends Controller
{
    /** Uno, desde «Uno por uno». */
    public function agregar(Request $request, string $enlace): JsonResponse|RedirectResponse
    {
        $vendedor = $this->vendedor($enlace);
        [$pedido, $errores] = PedidosVendedor::agregar($vendedor, $request->only(['nombre', 'celular', 'que_es']));

        if (! $request->expectsJson()) {
            return $pedido !== null
                ? $this->volver($vendedor, 'Anotado: ' . $pedido->destinatario_nombre . '.')
                : $this->volver($vendedor, null)->withErrors($errores, 'pedidos')->withInput($request->only(['nombre', 'celular', 'que_es']));
        }

        if ($pedido === null) {
            return response()->json(['errores' => $errores], 422);
        }

        return response()->json([
            'pedido' => PedidosVendedor::paraLaPagina($pedido),
            'cuantos' => PedidosVendedor::cuantos($vendedor),
        ], 201);
    }

    /** «Elegir de mis clientes»: a quienes ya les envió, con su celular. Se pide recién al tocarlo. */
    public function clientes(string $enlace): JsonResponse
    {
        return response()->json(['clientes' => ClientesDelVendedor::lista($this->vendedor($enlace))])
            ->withHeaders(['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    /** «Pegar una lista»: se guarda lo que está bien y lo demás vuelve al cuadro, con lo que le falta. */
    public function lista(Request $request, string $enlace): JsonResponse|RedirectResponse
    {
        $vendedor = $this->vendedor($enlace);
        $texto = mb_substr((string) $request->input('texto', ''), 0, 60000);
        $filas = array_slice(PedidosVendedor::leerTexto($texto), 0, PedidosVendedor::FILAS_EXCEL);

        if ($filas === []) {
            return $this->sinNada($request, $vendedor, 'Pegue su lista en el cuadro: un pedido por renglón.');
        }

        $resultado = PedidosVendedor::agregarVarios($vendedor, $filas);
        // Lo que no se guardó queda en el cuadro para corregirlo
        $sobrante = implode("\n", array_map(fn (array $e): string => str_replace(' · ', ', ', $e['texto']), $resultado['errores']));

        if (! $request->expectsJson()) {
            return $this->volver($vendedor, $this->resumen($resultado))->withInput(['texto' => $sobrante]);
        }

        return $this->respuesta($vendedor, $resultado, ['sobrante' => $sobrante]);
    }

    /** «Subir Excel»: la primera hoja, con la plantilla o con su propio Excel. */
    public function excel(Request $request, string $enlace): JsonResponse|RedirectResponse
    {
        $vendedor = $this->vendedor($enlace);
        $validador = Validator::make($request->all(), [
            'archivo' => ['required', 'file', 'max:' . PedidosVendedor::KB_EXCEL, 'extensions:xlsx,xls,csv'],
        ], [
            'archivo.required' => 'Elija el archivo de Excel.',
            'archivo.max' => 'El archivo es muy grande: hasta 1 MB.',
            'archivo.extensions' => 'Suba un archivo de Excel (.xlsx o .xls) o un .csv.',
            'archivo.*' => 'No se pudo subir el archivo: inténtelo de nuevo.',
        ]);

        if ($validador->fails()) {
            return $this->sinNada($request, $vendedor, $validador->errors()->first());
        }

        $archivo = $request->file('archivo');

        try {
            $filas = PedidosVendedor::leerExcel($archivo->getRealPath(), $archivo->getClientOriginalExtension());
        } catch (\RuntimeException $e) {
            return $this->sinNada($request, $vendedor, $e->getMessage());
        }

        if ($filas === []) {
            return $this->sinNada($request, $vendedor, 'El archivo no tiene pedidos: llene la hoja desde la fila 2, un pedido por fila.');
        }

        $resultado = PedidosVendedor::agregarVarios($vendedor, $filas);

        if (! $request->expectsJson()) {
            return $this->volver($vendedor, $this->resumen($resultado));
        }

        return $this->respuesta($vendedor, $resultado);
    }

    /** «Corregir» uno que todavía está por traer. */
    public function editar(Request $request, string $enlace, int $pedido): JsonResponse
    {
        $vendedor = $this->vendedor($enlace);
        [$editado, $errores] = PedidosVendedor::editar($vendedor, $pedido, $request->only(['nombre', 'celular', 'que_es']));

        if ($editado === null && $errores === []) {
            return response()->json(['errores' => ['general' => self::YA_NO_ESTA]], 404);
        }

        if ($editado === null) {
            return response()->json(['errores' => $errores], 422);
        }

        return response()->json(['pedido' => PedidosVendedor::paraLaPagina($editado)]);
    }

    /** «Quitar» uno que todavía está por traer. */
    public function quitar(Request $request, string $enlace, int $pedido): JsonResponse|RedirectResponse
    {
        $vendedor = $this->vendedor($enlace);
        $quitado = PedidosVendedor::quitar($vendedor, $pedido);

        if (! $request->expectsJson()) {
            return $this->volver($vendedor, $quitado ? 'Pedido quitado.' : self::YA_NO_ESTA);
        }

        return response()->json(['cuantos' => PedidosVendedor::cuantos($vendedor)], $quitado ? 200 : 404);
    }

    /** «Quitar todos» los que están por traer. */
    public function quitarTodos(Request $request, string $enlace): JsonResponse|RedirectResponse
    {
        $vendedor = $this->vendedor($enlace);
        $quitados = PedidosVendedor::quitarTodos($vendedor);

        if (! $request->expectsJson()) {
            return $this->volver($vendedor, $quitados === 1 ? 'Quitó 1 pedido.' : "Quitó {$quitados} pedidos.");
        }

        return response()->json(['quitados' => $quitados, 'cuantos' => 0]);
    }

    /** La plantilla de Excel para llenar. */
    public function plantilla(string $enlace): BinaryFileResponse
    {
        $this->vendedor($enlace);

        return response()->download(PedidosVendedor::plantilla(), 'pedidos-encarbox.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
        ])->deleteFileAfterSend();
    }

    private const YA_NO_ESTA = 'Ese pedido ya no está: puede que ya lo hayamos registrado. Vuelva a cargar la página.';

    /** El vendedor de ese enlace; un enlace que no existe (o que se cambió) es un 404. */
    private function vendedor(string $enlace): Vendedor
    {
        return Vendedor::query()->where('enlace', $enlace)->firstOr(fn () => abort(404, 'Este enlace no funciona.'));
    }

    private function volver(Vendedor $vendedor, ?string $aviso): RedirectResponse
    {
        $respuesta = redirect()->to($vendedor->url() . '#pedidos');

        return $aviso !== null ? $respuesta->with('pedidos_aviso', $aviso) : $respuesta;
    }

    /** Nada que guardar: el cuadro vacío, un archivo que no se pudo leer. */
    private function sinNada(Request $request, Vendedor $vendedor, string $error): JsonResponse|RedirectResponse
    {
        if (! $request->expectsJson()) {
            return $this->volver($vendedor, null)->withErrors(['general' => $error], 'pedidos')->withInput($request->only('texto'));
        }

        return response()->json(['errores' => ['general' => $error]], 422);
    }

    /** @param  array{guardados: Collection, errores: array}  $resultado */
    private function respuesta(Vendedor $vendedor, array $resultado, array $mas = []): JsonResponse
    {
        return response()->json([
            'guardados' => $resultado['guardados']->map(PedidosVendedor::paraLaPagina(...))->values(),
            'errores' => $resultado['errores'],
            'cuantos' => PedidosVendedor::cuantos($vendedor),
        ] + $mas);
    }

    /** «Se anotaron 12. No se pudieron anotar 2: Renglón 4: Falta el celular.» */
    private function resumen(array $resultado): string
    {
        $guardados = $resultado['guardados']->count();
        $texto = $guardados === 1 ? 'Se anotó 1 pedido.' : "Se anotaron {$guardados} pedidos.";

        if ($resultado['errores'] !== []) {
            $texto .= ' No se pudieron anotar ' . count($resultado['errores']) . ': '
                . implode(' ', array_map(fn (array $e): string => $e['donde'] . ': ' . $e['error'], array_slice($resultado['errores'], 0, 10)));
        }

        return $texto;
    }
}
