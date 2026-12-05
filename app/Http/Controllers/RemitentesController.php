<?php

namespace App\Http\Controllers;

use App\Models\Vendedor;
use App\Support\Permisos;
use App\Support\Telefono;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Las sugerencias del remitente en Registrar paquete (5 de diciembre, a pedido de Franz): al escribir «sti» en el nombre
 * aparecen los vendedores que coinciden («Stiven Store · 7001 2345»), y al elegir uno se llenan solos su nombre y su
 * celular (public/js/registro.js). Busca por el nombre o por el celular. Solo para quienes registran.
 */
class RemitentesController extends Controller
{
    /** Cuántas sugerencias como mucho. */
    public const MAXIMO = 8;

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $texto = trim(mb_substr((string) $request->query('q', ''), 0, 60));
        $digitos = preg_replace('/\D/', '', $texto);

        // Con una sola letra trae demasiado: desde dos, o desde 3 cifras del celular
        if (mb_strlen($texto) < 2) {
            return response()->json(['vendedores' => []]);
        }

        $vendedores = Vendedor::query()
            ->where(function ($q) use ($texto, $digitos): void {
                // LIKE con los comodines del texto escapados: «50%» no es «cualquier cosa»
                $q->where('nombre', 'like', '%' . addcslashes($texto, '%_\\') . '%');

                if (strlen($digitos) >= 3) {
                    $q->orWhere('telefono', 'like', '%' . $digitos . '%');
                }
            })
            ->where('nombre', '!=', 'Sin nombre')
            // Primero los que empiezan con lo escrito, después los que más se usaron hace poco
            ->orderByRaw('CASE WHEN nombre LIKE ? THEN 0 ELSE 1 END', [addcslashes($texto, '%_\\') . '%'])
            ->orderByDesc('updated_at')
            ->limit(self::MAXIMO)
            ->get(['id', 'nombre', 'telefono']);

        return response()->json([
            'vendedores' => $vendedores->map(fn (Vendedor $v): array => [
                'nombre' => $v->nombre,
                // Como se escribe en el campo: 8 dígitos los de Bolivia, con su código los de otro país
                'celular' => Telefono::corto($v->telefono),
            ])->values(),
        ])->header('Cache-Control', 'no-store');
    }
}
