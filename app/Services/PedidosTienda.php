<?php

namespace App\Services;

use App\Models\Package;
use App\Models\PedidoVendedor;
use App\Models\Vendedor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Los pedidos de la tienda en línea (mira "Tienda en línea"). Al confirmar un pedido allá, la tienda lo manda aquí y queda
 * como un pedido por traer de la tienda, que es un vendedor más (su nombre y su WhatsApp de pedidos). En la oficina se
 * registra como siempre, con «Traer pedidos de un vendedor»: desde ahí sigue como cualquier paquete (el aviso, el
 * domicilio, la ruta, el seguimiento). El producto lo cobra la tienda por su cuenta: aquí no hay montos.
 *
 * Lo que Franz eligió (8 de diciembre): pasan todos los pedidos (para retirar en la oficina y a domicilio), uno por
 * pedido aunque tenga productos de varias vendedoras (el remitente es la tienda), y llegan solos al confirmarlos.
 *
 * El domicilio desde el principio (9 de diciembre, lo eligió Franz): el cliente ya eligió «A domicilio» y escribió su
 * dirección en la tienda. Su aviso le pide la ubicación de una vez (PlantillasNuevas::AVISO_DOMICILIO) y, al mandarla, el
 * domicilio queda pedido con la dirección de la tienda como referencia: no se le vuelve a preguntar.
 */
class PedidosTienda
{
    /** Así son los números de pedido de la tienda: «T-0001». */
    public const NUMERO = '/^[A-Z]{1,3}-\d{1,10}$/';

    /**
     * Anota el pedido de la tienda o, si ya estaba por traer, lo pone al día (la tienda lo reintenta si no le llegó la
     * respuesta: nunca queda dos veces). Uno ya registrado no se toca. [su estado o null, errores por campo].
     *
     * @param  array<string, mixed>  $entrada  numero, cliente_nombre, cliente_celular, que_es, remitente_nombre, remitente_telefono,
     *                                        entrega («domicilio» u «oficina») y direccion (la de un domicilio)
     * @return array{0: ?array<string, mixed>, 1: array<string, string>}
     */
    public static function anotar(array $entrada): array
    {
        $numero = self::numero($entrada['numero'] ?? null);
        [$errores, $datos] = PedidosVendedor::revisar(
            $entrada['cliente_nombre'] ?? null, $entrada['cliente_celular'] ?? null, $entrada['que_es'] ?? null);

        if ($numero === null) {
            $errores['numero'] = 'Falta el número del pedido (como T-0001).';
        }

        // El remitente es la tienda: un vendedor más, por su celular, como cualquier remitente
        $vendedor = Vendedor::anotar(self::texto($entrada['remitente_telefono'] ?? null), self::texto($entrada['remitente_nombre'] ?? null));
        if ($vendedor === null) {
            $errores['remitente_telefono'] = 'El WhatsApp de la tienda no es válido: revísalo en la configuración de la tienda.';
        }

        if ($errores !== []) {
            return [null, $errores];
        }

        // Sin «entrega» (la tienda de antes), para retirar en la oficina: como siempre
        $domicilio = ($entrada['entrega'] ?? null) === 'domicilio';
        $entrega = [
            'tienda_entrega' => $domicilio ? 'domicilio' : 'oficina',
            'tienda_direccion' => $domicilio ? (self::direccionLimpia($entrada['direccion'] ?? null) ?: null) : null,
        ];

        try {
            return DB::transaction(fn () => self::guardar($numero, $vendedor, $datos, $entrega));
        } catch (UniqueConstraintViolationException) {
            // Dos envíos del mismo pedido a la vez: el otro ya lo anotó
            return [self::estado(PedidoVendedor::query()->where('tienda_pedido', $numero)->firstOrFail()), []];
        }
    }

    /**
     * La tienda canceló el pedido: se quita si todavía está por traer. Uno ya registrado queda (el paquete está en la
     * oficina: se resuelve aquí) y se devuelve su estado, para que la tienda lo diga.
     *
     * @return array<string, mixed>
     */
    public static function quitar(mixed $numero): array
    {
        $numero = self::numero($numero);
        $pedido = $numero === null ? null : PedidoVendedor::query()->with('paquete')->where('tienda_pedido', $numero)->first();

        if ($pedido === null) {
            return ['numero' => $numero, 'estado' => 'no_esta'];
        }

        // Revisa y borra en una sola consulta: si justo lo registraron, no se borra
        $borrado = PedidoVendedor::query()->whereKey($pedido->getKey())->where('estado', 'pendiente')->delete() > 0;

        return $borrado ? ['numero' => $numero, 'estado' => 'quitado'] : self::estado($pedido->refresh()->load('paquete'));
    }

    /** Cuántos pide la tienda de una vez al ponerse al día. */
    public const MAX_NUMEROS = 200;

    /**
     * Cómo van los pedidos de la tienda, para que se ponga al día (cada 10 minutos). Solo los suyos: se buscan por su
     * número de la tienda, nunca por el número del paquete. Los que no están (nunca llegaron, se quitaron o pasaron 30
     * días sin registrarse) vienen como «no_esta».
     *
     * @return array<int, array<string, mixed>>
     */
    public static function estados(mixed $numeros): array
    {
        $numeros = collect(is_array($numeros) ? $numeros : [])
            ->map(fn ($n) => self::numero($n))
            ->filter()
            ->unique()
            ->take(self::MAX_NUMEROS)
            ->values();

        $pedidos = PedidoVendedor::query()->with('paquete.repartidor')->whereIn('tienda_pedido', $numeros)->get()->keyBy('tienda_pedido');

        return $numeros->map(fn (string $numero) => isset($pedidos[$numero])
            ? self::estado($pedidos[$numero])
            : ['numero' => $numero, 'estado' => 'no_esta'])->all();
    }

    /** @return array{numero: string, estado: string, codigo: ?string, paquete: ?array<string, ?string>} */
    public static function estado(PedidoVendedor $pedido): array
    {
        $registrado = $pedido->estado === 'registrado';
        $paquete = $registrado ? $pedido->paquete : null;

        return [
            'numero' => $pedido->tienda_pedido,
            'estado' => $registrado ? 'registrado' : 'por_traer',
            'codigo' => $paquete?->codigo,
            'paquete' => $paquete ? self::paquete($paquete) : null,
        ];
    }

    /**
     * Cómo va el paquete, con las mismas palabras que ve el cliente en el seguimiento (SeguimientoPaquete::estado):
     * clave (oficina, cobro, pago, en_ruta, entregado, devuelto…), titulo («En camino») y el enlace del seguimiento.
     * Sin montos, sin la dirección y sin quién lo lleva.
     *
     * @return array{clave: string, titulo: string, entregado_at: ?string, seguimiento: string}
     */
    private static function paquete(Package $paquete): array
    {
        $seguimiento = SeguimientoPaquete::estado($paquete);

        return [
            'clave' => $seguimiento['clave'],
            'titulo' => $seguimiento['titulo'],
            'entregado_at' => $paquete->estado === 'entregado' ? $paquete->fecha_entrega?->toAtomString() : null,
            'seguimiento' => SeguimientoPaquete::enlace($paquete),
        ];
    }

    /**
     * El pedido de la tienda a domicilio que se registró como este paquete, o null (uno para retirar en la oficina, de
     * un vendedor o registrado a mano).
     */
    public static function aDomicilio(Package $paquete): ?PedidoVendedor
    {
        if (! $paquete->exists) {
            return null;
        }

        return PedidoVendedor::query()
            ->where('package_id', $paquete->getKey())
            ->whereNotNull('tienda_pedido')
            ->where('tienda_entrega', 'domicilio')
            ->first();
    }

    /** La dirección que el cliente escribió en la tienda para este paquete, o null si no es un domicilio de la tienda. */
    public static function direccion(Package $paquete): ?string
    {
        $direccion = trim((string) self::aDomicilio($paquete)?->tienda_direccion);

        return $direccion !== '' ? $direccion : null;
    }

    /** @return array{0: array<string, mixed>, 1: array<string, string>} */
    private static function guardar(string $numero, Vendedor $vendedor, array $datos, array $entrega): array
    {
        $pedido = PedidoVendedor::query()->with('paquete')->where('tienda_pedido', $numero)->lockForUpdate()->first();

        if ($pedido?->estado === 'registrado') {
            return [self::estado($pedido), []];
        }

        if ($pedido === null && PedidosVendedor::cuantos($vendedor) >= PedidosVendedor::MAXIMO) {
            return [null, ['general' => 'La tienda tiene ' . PedidosVendedor::MAXIMO . ' pedidos por traer: registren los que ya están antes de mandar más.']];
        }

        $pedido ??= new PedidoVendedor;
        $pedido->fill($datos);
        // Fuera de $fillable a propósito: el vendedor y el número los pone solo este servicio
        $pedido->forceFill(['vendedor_id' => $vendedor->getKey(), 'tienda_pedido' => $numero, ...$entrega]);
        // Uno que se volvió a mandar cuenta sus 30 días desde ahora (PedidosVendedor::DIAS)
        if ($pedido->exists) {
            $pedido->created_at = now();
        }
        $pedido->save();

        return [self::estado($pedido), []];
    }

    private static function numero(mixed $numero): ?string
    {
        $numero = mb_strtoupper(trim(self::texto($numero)));

        return preg_match(self::NUMERO, $numero) ? $numero : null;
    }

    /** En un solo renglón (va en el mensaje al cliente y en la dirección del domicilio), hasta 300 letras. */
    private static function direccionLimpia(mixed $valor): string
    {
        $texto = is_scalar($valor) ? trim(preg_replace('/\s+/u', ' ', (string) $valor) ?? '') : '';

        return mb_substr($texto, 0, 300);
    }

    private static function texto(mixed $valor): string
    {
        return is_scalar($valor) ? mb_substr((string) $valor, 0, 255) : '';
    }
}
