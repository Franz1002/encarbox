<?php

namespace App\Http\Controllers;

use App\Models\Package;
use App\Services\EnlaceVendedor;
use App\Support\Permisos;
use App\Support\Telefono;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Las sugerencias del destinatario en Registrar paquete (22 de diciembre, a pedido de Franz): al escribir su nombre, los
 * clientes que ya recibieron algo, primero los de ese remitente y después los de otros. Al elegir uno se llenan su nombre y
 * su celular (public/js/registro.js, con el mismo motor que el remitente). Nunca se llena solo: hay clientes distintos con
 * el mismo nombre, y por eso cada uno va con su celular. Solo para quienes registran.
 */
class DestinatariosController extends Controller
{
    public const MAXIMO = 8;

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $pedir = fn (string $campo): string => is_string($valor = $request->query($campo)) ? trim(mb_substr($valor, 0, 60)) : '';
        $texto = $pedir('q');
        $digitos = (string) preg_replace('/\D/', '', $texto);

        if (mb_strlen($texto) < 2) {
            return response()->json(['vendedores' => []]);
        }

        $remitente = Telefono::normalizar($pedir('de')) ?? '';
        $parecido = addcslashes($texto, '%_\\');

        // Uno por celular
        $clientes = Package::query()
            ->whereNotNull('destinatario_telefono')
            ->where('destinatario_telefono', '!=', '')
            // Lo que se le devuelve a una vendedora va a ella, que no es una clienta
            ->where('devolucion_vendedora', false)
            ->where(function ($q) use ($parecido, $digitos): void {
                $q->where('destinatario_nombre', 'like', '%' . $parecido . '%');

                if (strlen($digitos) >= 3) {
                    $q->orWhere('destinatario_telefono', 'like', '%' . $digitos . '%');
                }
            })
            ->toBase()
            ->selectRaw('destinatario_telefono, MAX(id) as ultimo, SUM(CASE WHEN remitente_telefono = ? THEN 1 ELSE 0 END) as suyos', [$remitente])
            ->selectRaw('MIN(CASE WHEN destinatario_nombre LIKE ? THEN 0 ELSE 1 END) as orden', [$parecido . '%'])
            ->groupBy('destinatario_telefono')
            ->orderByRaw('CASE WHEN SUM(CASE WHEN remitente_telefono = ? THEN 1 ELSE 0 END) > 0 THEN 0 ELSE 1 END', [$remitente])
            ->orderBy('orden')
            ->orderByDesc('ultimo')
            ->limit(self::MAXIMO)
            ->get();
        $ultimos = Package::query()->whereKey($clientes->pluck('ultimo')->all())->toBase()->get(['id', 'destinatario_nombre', 'created_at'])->keyBy('id');

        return response()->json([
            // Con la forma que espera el motor de sugerencias, la misma del remitente
            'vendedores' => $clientes->filter(fn (object $c): bool => $ultimos->has($c->ultimo))->map(fn (object $c): array => [
                'nombre' => trim((string) $ultimos[$c->ultimo]->destinatario_nombre),
                'celular' => Telefono::corto($c->destinatario_telefono),
                'detalle' => ((int) $c->suyos > 0 ? '' : 'De otro remitente · ') . 'el último, el ' . EnlaceVendedor::fecha(Carbon::parse($ultimos[$c->ultimo]->created_at)),
            ])->values(),
        ])->header('Cache-Control', 'no-store');
    }
}
