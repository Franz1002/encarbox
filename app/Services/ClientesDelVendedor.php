<?php

namespace App\Services;

use App\Models\Package;
use App\Models\Vendedor;
use App\Support\Telefono;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * «Mis clientes» en la página del vendedor (22 de diciembre, la tercera de las mejoras que eligió Franz): a quienes ya les
 * envió, para llenar un pedido con un toque. Salen de sus paquetes, uno por celular y con el último nombre: no hay una
 * lista aparte que mantener.
 *
 * Van con el celular completo: lo eligió Franz, sabiendo que quien tenga el enlace los ve todos. Por eso no van en la
 * página: se piden recién al tocar «Elegir de mis clientes» (PedidosVendedorController::clientes).
 */
final class ClientesDelVendedor
{
    /** Los más nuevos, si tuviera más. */
    public const MAXIMO = 500;

    /** ¿Tiene a quién elegir? */
    public static function hay(Vendedor $vendedor): bool
    {
        return self::consulta($vendedor)->exists();
    }

    /**
     * Por orden alfabético (Franz, 22 de diciembre). Con dos del mismo nombre, el celular y el detalle dicen cuál es cuál.
     *
     * @return array<int, array{nombre: string, celular: string, detalle: string}>
     */
    public static function lista(Vendedor $vendedor): array
    {
        $porCelular = self::consulta($vendedor)
            ->toBase()
            ->selectRaw('destinatario_telefono, COUNT(*) as cuantos, MAX(id) as ultimo')
            ->groupBy('destinatario_telefono')
            ->orderByDesc('ultimo')
            ->limit(self::MAXIMO)
            ->get();
        $ultimos = Package::query()->whereKey($porCelular->pluck('ultimo')->all())->toBase()->get(['id', 'destinatario_nombre', 'created_at'])->keyBy('id');

        return $porCelular
            ->filter(fn (object $c): bool => $ultimos->has($c->ultimo))
            ->map(fn (object $c): array => [
                'nombre' => trim((string) $ultimos[$c->ultimo]->destinatario_nombre),
                'celular' => Telefono::corto($c->destinatario_telefono),
                'detalle' => ((int) $c->cuantos === 1 ? '1 paquete, el ' : $c->cuantos . ' paquetes, el último el ')
                    . EnlaceVendedor::fecha(Carbon::parse($ultimos[$c->ultimo]->created_at)),
            ])
            ->sortBy(fn (array $c): string => Str::lower(Str::ascii($c['nombre'])) . ' ' . $c['celular'], SORT_NATURAL)
            ->values()
            ->all();
    }

    /** Sus paquetes para clientes: una devolución que le guardamos va a su propio celular. */
    private static function consulta(Vendedor $vendedor): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $vendedor->paquetes()
            ->whereNotNull('destinatario_telefono')
            ->where('destinatario_telefono', '!=', '')
            ->where('destinatario_telefono', '!=', $vendedor->telefono);
    }
}
