<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\CierreCaja;
use App\Models\Movimiento;
use App\Support\Permisos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Las salidas de la caja (V4, parte 4c, 21 de diciembre; las pidió el contador y Franz eligió 1A y 2A): un gasto
 * o un retiro (la plata que se saca para un socio
 * o para depositar). Las anotan administradores y caja desde «Caja ahora», en el momento en que sale la plata.
 *
 * Quedan en el libro de caja como un movimiento en negativo (como una devolución), en la caja de su sucursal: restan
 * del efectivo que tendría que haber y el cierre las muestra aparte de lo cobrado. Como todo el libro, no se editan ni
 * se borran: una salida mal anotada se corrige con un ajuste (corregir, desde el Libro de caja). Cada una va a la bitácora («cobros»). La foto del recibo,
 * si la hay, queda en storage/app/private/salidas y se ve por una ruta con sesión (SalidaComprobanteController).
 */
final class SalidasCaja
{
    /** Lo más que se anota de una vez, en Bs: frena un número mal escrito (50000 por 500). */
    public const MAXIMO = 50000;

    /** De dónde sale la plata. */
    public const DE_DONDE = [
        'efectivo' => 'Efectivo de la caja',
        'qr' => 'La cuenta (QR o banco)',
    ];

    public const CARPETA = 'private/salidas';

    /** Lo que entra en la descripción y en el motivo (movimientos.concepto y movimientos.nota). */
    public const LARGO = 160;

    /**
     * Anota la salida y devuelve el movimiento. $descripcion dice en qué se gastó o para quién es el retiro. La
     * $categoria de un gasto ya no se pide (Movimiento::CATEGORIAS).
     *
     * @throws InvalidArgumentException si falta algo o el monto no sirve
     */
    public static function anotar(string $tipo, float $monto, string $deDonde, string $descripcion, ?string $categoria = null, ?string $comprobante = null): Movimiento
    {
        abort_unless(Permisos::puede(Permisos::SALIDAS), 403);

        $sucursal = Sucursales::deLaCaja();
        $descripcion = trim($descripcion);
        $monto = round($monto, 2);

        if ($sucursal === null) {
            throw new InvalidArgumentException('Elige arriba la sucursal de la caja.');
        }

        if (! in_array($tipo, Movimiento::SALIDAS, true) || ! array_key_exists($deDonde, self::DE_DONDE)) {
            throw new InvalidArgumentException('Elige qué es y de dónde sale.');
        }

        if ($monto <= 0 || $monto > self::MAXIMO) {
            throw new InvalidArgumentException('Escribe un monto mayor a cero.');
        }

        if ($categoria !== null && ! array_key_exists($categoria, Movimiento::CATEGORIAS)) {
            throw new InvalidArgumentException('Esa categoría no existe.');
        }

        if (mb_strlen($descripcion) < 3) {
            throw new InvalidArgumentException($tipo === 'gasto' ? 'Escribe en qué se gastó.' : 'Escribe para quién o para qué es el retiro.');
        }

        $movimiento = Movimiento::create([
            'sucursal_id' => $sucursal,
            'tipo' => $tipo,
            'monto' => -$monto,
            'metodo' => $deDonde,
            'concepto' => mb_substr($descripcion, 0, self::LARGO),
            'categoria' => $tipo === 'gasto' ? $categoria : null,
            'comprobante' => $comprobante,
        ]);

        Bitacora::anotar('cobros', $tipo === 'gasto' ? 'Anotó un gasto de caja' : 'Anotó un retiro de caja', $movimiento, array_values(array_filter([
            Bitacora::dato('Monto', CobroDomicilio::bs($monto)),
            $tipo === 'gasto' && $categoria !== null ? Bitacora::dato('Categoría', Movimiento::CATEGORIAS[$categoria]) : null,
            Bitacora::dato('De', self::DE_DONDE[$deDonde]),
            Bitacora::dato('Detalle', $descripcion),
            Sucursales::hayVarias() ? Bitacora::dato('Sucursal', Sucursales::nombreDe($sucursal)) : null,
            $comprobante !== null ? Bitacora::dato('Recibo', 'con foto') : null,
        ])));

        return $movimiento;
    }

    /** ¿Esta persona puede corregirla? Un administrador, y la salida misma: no una de sus correcciones. */
    public static function puedeCorregir(Movimiento $salida): bool
    {
        return in_array($salida->tipo, Movimiento::SALIDAS, true) && Permisos::puede(Permisos::SALIDAS) && Permisos::esAdmin();
    }

    /**
     * Cómo queda una salida con sus correcciones: qué es, de qué categoría, de dónde salió y cuánto.
     *
     * @return array{tipo: string, categoria: ?string, de_donde: ?string, monto: float}
     */
    public static function comoQuedo(Movimiento $salida): array
    {
        $ultima = self::suyas($salida)
            ->groupBy(fn (Movimiento $m): string => $m->tipoDeSalida() . '|' . $m->categoria)
            ->map(fn ($grupo): array => [
                'tipo' => $grupo->first()->tipoDeSalida(),
                'categoria' => $grupo->first()->categoria,
                'de_donde' => $grupo->groupBy('metodo')->map(fn ($g): float => (float) $g->sum('monto'))->sort()->keys()->first() ?: $salida->metodo,
                'monto' => -round((float) $grupo->sum('monto'), 2),
            ])
            ->first(fn (array $g): bool => $g['monto'] > 0.004);

        return $ultima ?? ['tipo' => $salida->tipo, 'categoria' => $salida->categoria, 'de_donde' => $salida->metodo, 'monto' => 0.0];
    }

    /** ¿La caja de ese día ya se cerró? Entonces esa plata ya se contó. */
    public static function yaSeCerro(Movimiento $salida): bool
    {
        return (int) $salida->getKey() <= (int) (CierreCaja::ultimo((int) $salida->sucursal_id)?->hasta_id ?? 0);
    }

    /**
     * Corrige una salida mal anotada (22 de diciembre): el libro no se toca, y lo que cambia va en movimientos de «ajuste»
     * que cuentan con las salidas (Movimiento::esSalida). $monto en 0: esa salida no existió.
     *
     * Si la caja de ese día ya se cerró, su efectivo ya se contó y la diferencia quedó en ese cierre: la corrección
     * arregla los informes, pero va sin forma de pago, para no mover lo que tendría que haber en la caja de hoy.
     *
     * @throws InvalidArgumentException si falta algo o no cambia nada
     */
    public static function corregir(Movimiento $salida, string $tipo, float $monto, ?string $deDonde, string $motivo): void
    {
        abort_unless(self::puedeCorregir($salida), 403);

        $monto = round($monto, 2);
        $motivo = trim($motivo);
        if ($monto < 0 || $monto > self::MAXIMO) {
            throw new InvalidArgumentException('Escribe un monto que sirva, o 0 si no salió nada.');
        }

        if (! in_array($tipo, Movimiento::SALIDAS, true)) {
            throw new InvalidArgumentException('Elige qué era.');
        }

        if (mb_strlen($motivo) < 3) {
            throw new InvalidArgumentException('Escribe por qué se corrige.');
        }

        DB::transaction(function () use ($salida, $tipo, $monto, $deDonde, $motivo): void {
            // De a una: dos personas corrigiendo la misma a la vez la dejarían mal
            Movimiento::query()->whereKey($salida->getKey())->lockForUpdate()->first();

            $antes = self::comoQuedo($salida);
            $cerrada = self::yaSeCerro($salida);
            // La categoría de uno de antes se queda: no se pregunta
            $categoria = $tipo === 'gasto' && $antes['tipo'] === 'gasto' ? $antes['categoria'] : null;
            $deDonde = $cerrada ? $antes['de_donde'] : $deDonde;

            if (! array_key_exists((string) $deDonde, self::DE_DONDE)) {
                throw new InvalidArgumentException('Elige de dónde salió.');
            }

            // Lo que ya suma cada cosa y lo que tendría que sumar: la diferencia es lo que se anota
            $clave = fn (string $t, ?string $c, ?string $m): string => implode('|', [$t, (string) $c, $cerrada ? '' : (string) $m]);
            $faltan = self::suyas($salida)
                ->groupBy(fn (Movimiento $m): string => $clave($m->tipoDeSalida(), $m->categoria, $m->metodo))
                ->map(fn ($grupo): float => -(float) $grupo->sum('monto'))
                ->all();
            $como = $clave($tipo, $categoria, $deDonde);
            $faltan[$como] = ($faltan[$como] ?? 0.0) - $monto;
            $faltan = array_filter(array_map(fn (float $d): float => round($d, 2), $faltan), fn (float $d): bool => abs($d) > 0.004);

            if ($faltan === []) {
                throw new InvalidArgumentException('No cambiaste nada.');
            }

            foreach ($faltan as $cual => $diferencia) {
                [$t, $c, $m] = explode('|', $cual);

                Movimiento::create([
                    'sucursal_id' => $salida->sucursal_id,
                    'tipo' => 'ajuste',
                    'salida' => $t,
                    'corrige_id' => $salida->getKey(),
                    'categoria' => $c !== '' ? $c : null,
                    'metodo' => $m !== '' ? $m : null,
                    'monto' => $diferencia,
                    'concepto' => mb_substr('Corrige: ' . $salida->concepto, 0, self::LARGO),
                    'nota' => mb_substr($motivo, 0, self::LARGO),
                ]);
            }

            $palabras = fn (string $t, ?string $c): string => Movimiento::TIPOS[$t] . ($c !== null ? ' · ' . (Movimiento::CATEGORIAS[$c] ?? $c) : '');

            Bitacora::anotar('cobros', $antes['tipo'] === 'gasto' ? 'Corrigió un gasto de caja' : 'Corrigió un retiro de caja', $salida, array_values(array_filter([
                Bitacora::dato('Detalle', $salida->concepto),
                abs($antes['monto'] - $monto) > 0.004 ? Bitacora::cambio('Monto', CobroDomicilio::bs($antes['monto']), CobroDomicilio::bs($monto)) : null,
                [$antes['tipo'], $antes['categoria']] !== [$tipo, $categoria] ? Bitacora::cambio('Qué era', $palabras($antes['tipo'], $antes['categoria']), $palabras($tipo, $categoria)) : null,
                $antes['de_donde'] !== $deDonde ? Bitacora::cambio('De', self::DE_DONDE[$antes['de_donde']] ?? null, self::DE_DONDE[$deDonde]) : null,
                Bitacora::dato('Por qué', $motivo),
                $cerrada ? Bitacora::dato('Caja', 'De un día ya cerrado: no cambia el efectivo de hoy') : null,
            ])));
        });
    }

    /**
     * Los gastos y retiros de esos movimientos, uno por uno y ya corregidos, para que se vean al cerrar la caja, en su
     * ticket y en el reporte del mes. Uno corregido a 0 no sale.
     *
     * @return array<int, array{tipo: string, fecha: Carbon, concepto: string, de: ?string, monto: float}>
     */
    public static function lista(Builder $movimientos): array
    {
        return (clone $movimientos)->salidas()->orderBy('id')->get()
            ->groupBy(fn (Movimiento $m): string => ($m->corrige_id ?? $m->getKey()) . '|' . $m->tipoDeSalida())
            ->map(function (Collection $grupo): array {
                $primero = $grupo->first();

                return [
                    'tipo' => $primero->tipoDeSalida(),
                    'fecha' => $primero->fecha,
                    'concepto' => preg_replace('/^Corrige: /u', '', (string) $primero->concepto),
                    // De donde salió más, si se corrigió de la caja al QR
                    'de' => $grupo->groupBy('metodo')->map(fn (Collection $g): float => (float) $g->sum('monto'))->sort()->keys()->first() ?: null,
                    'monto' => -round((float) $grupo->sum(fn (Movimiento $m): float => (float) $m->monto), 2),
                ];
            })
            ->filter(fn (array $s): bool => abs($s['monto']) > 0.004)
            ->values()
            ->all();
    }

    /** La salida y sus correcciones, de la más vieja a la más nueva. */
    private static function suyas(Movimiento $salida): Collection
    {
        return Movimiento::withoutGlobalScope(Movimiento::FILTRO_SUCURSAL)
            ->where(fn ($q) => $q->whereKey($salida->getKey())->orWhere('corrige_id', $salida->getKey()))
            ->orderBy('id')
            ->get();
    }

    /** «Gasto · Transporte», «Retiro» o «Corrección · Retiro», para el libro y el Excel. */
    public static function etiqueta(Movimiento $movimiento): string
    {
        $tipo = Movimiento::TIPOS[$movimiento->salida ?? $movimiento->tipo] ?? $movimiento->tipo;

        return ($movimiento->corrige_id !== null ? 'Corrección · ' : '') . $tipo
            . ($movimiento->categoria !== null ? ' · ' . (Movimiento::CATEGORIAS[$movimiento->categoria] ?? $movimiento->categoria) : '');
    }
}
