<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\Movimiento;
use App\Support\Permisos;
use InvalidArgumentException;

/**
 * Las salidas de la caja (V4, parte 4c, 21 de diciembre; las pidió el contador y Franz eligió 1A y 2A): un gasto
 * (con su categoría: Transporte, Materiales, Servicios, Sueldos u Otro) o un retiro (la plata que se saca para un socio
 * o para depositar). Las anotan administradores y caja desde «Caja ahora», en el momento en que sale la plata.
 *
 * Quedan en el libro de caja como un movimiento en negativo (como una devolución), en la caja de su sucursal: restan
 * del efectivo que tendría que haber y el cierre las muestra aparte de lo cobrado. Como todo el libro, no se editan ni
 * se borran: una salida mal anotada se corrige con un ajuste. Cada una va a la bitácora («cobros»). La foto del recibo,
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

    /**
     * Anota la salida y devuelve el movimiento. $categoria solo en un gasto; en un retiro, $descripcion dice para quién.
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

        if ($tipo === 'gasto' && ! array_key_exists((string) $categoria, Movimiento::CATEGORIAS)) {
            throw new InvalidArgumentException('Elige la categoría del gasto.');
        }

        if (mb_strlen($descripcion) < 3) {
            throw new InvalidArgumentException($tipo === 'gasto' ? 'Escribe en qué se gastó.' : 'Escribe para quién o para qué es el retiro.');
        }

        $movimiento = Movimiento::create([
            'sucursal_id' => $sucursal,
            'tipo' => $tipo,
            'monto' => -$monto,
            'metodo' => $deDonde,
            'concepto' => mb_substr($descripcion, 0, 255),
            'categoria' => $tipo === 'gasto' ? $categoria : null,
            'comprobante' => $comprobante,
        ]);

        Bitacora::anotar('cobros', $tipo === 'gasto' ? 'Anotó un gasto de caja' : 'Anotó un retiro de caja', $movimiento, array_values(array_filter([
            Bitacora::dato('Monto', CobroDomicilio::bs($monto)),
            $tipo === 'gasto' ? Bitacora::dato('Categoría', Movimiento::CATEGORIAS[$categoria]) : null,
            Bitacora::dato('De', self::DE_DONDE[$deDonde]),
            Bitacora::dato('Detalle', $descripcion),
            Sucursales::hayVarias() ? Bitacora::dato('Sucursal', Sucursales::nombreDe($sucursal)) : null,
            $comprobante !== null ? Bitacora::dato('Recibo', 'con foto') : null,
        ])));

        return $movimiento;
    }

    /** «Gasto · Transporte» o «Retiro», para el libro y el Excel. */
    public static function etiqueta(Movimiento $movimiento): string
    {
        $tipo = Movimiento::TIPOS[$movimiento->tipo] ?? $movimiento->tipo;

        return $movimiento->categoria !== null ? $tipo . ' · ' . (Movimiento::CATEGORIAS[$movimiento->categoria] ?? $movimiento->categoria) : $tipo;
    }
}
