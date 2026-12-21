<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Bitacora;
use App\Models\CierreCaja;
use App\Models\Movimiento;
use App\Support\Domicilio;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * «Caja ahora» (2 de diciembre de 2026, a pedido de Franz: «un resumen corto del total de todo lo que tendría que
 * haber: efectivo, QR y el cambio»). Hasta ese día había que sacarlo del libro de caja sumando a mano, como hizo el
 * 30 de noviembre para comparar con la plata contada.
 *
 * Cuenta lo anotado en el libro de caja desde el último cierre, con la misma cuenta del cierre (CierreCaja::calcular):
 * lo que dice aquí es lo que el cierre va a dar como «esperado». Antes del primer cierre, desde el primer cobro.
 *
 * El cambio es la plata que queda en la caja para dar vuelto. Después de un cierre, es lo que quedó en la caja en ese
 * cierre (fondo_final). Antes del primero no estaba en ningún lado (el cierre lo pide recién ahí): lo anota un
 * administrador en la pantalla (el ajuste `caja.cambio`, con la bitácora) y el primer cierre lo trae ya escrito.
 *
 * Solo lee el libro: no cambia ni un movimiento. Si alguien saca plata de la caja sin hacer un cierre, aquí no se ve:
 * el retiro se anota al cerrar la caja. La ven administradores y caja (Permisos::CAJA_AHORA); el cambio lo anota un
 * administrador (Permisos::CAMBIAR_AJUSTES).
 */
final class CajaAhora
{
    /** El cambio anotado antes del primer cierre: ['monto' => 200.0, 'por' => 'Franz', 'cuando' => '2026-12-02 19:40:00']. */
    public const CLAVE_CAMBIO = 'caja.cambio';

    /** Lo más que se puede anotar de cambio, en Bs: frena un número mal escrito (20000 por 200). */
    public const CAMBIO_MAXIMO = 10000;

    /**
     * Lo que tendría que haber en este momento.
     *
     * @return array{
     *     hay_cierre: bool,
     *     desde: string,
     *     movimientos: int,
     *     efectivo: float,
     *     qr: float,
     *     total: float,
     *     cambio: float|null,
     *     cambio_de: string,
     *     en_caja: float,
     *     hoy: array{efectivo: float, qr: float, movimientos: int},
     * }
     */
    public static function ahora(): array
    {
        $ultimo = CierreCaja::ultimo();
        $cambio = self::cambio($ultimo);

        // La cuenta del cierre, sin contar ni retirar nada: así este número y el «esperado» del cierre son el mismo
        $cuenta = CierreCaja::calcular(
            (int) ($ultimo?->hasta_id ?? 0),
            CierreCaja::ultimoMovimiento(),
            (float) ($cambio['monto'] ?? 0),
            0,
            0,
        );

        $efectivo = (float) $cuenta['efectivo_cobrado'];
        $qr = (float) $cuenta['qr_esperado'];
        // Lo cobrado por QR, sin los gastos pagados desde la cuenta (el «QR» de arriba sí los resta: es lo que tendría
        // que haber en la cuenta)
        $qrCobrado = round((float) collect($cuenta['por_tipo'])->except(Movimiento::SALIDAS)->sum('qr'), 2);

        return [
            'hay_cierre' => $ultimo !== null,
            'desde' => self::desde($ultimo, $cuenta),
            'movimientos' => (int) $cuenta['movimientos'],
            'efectivo' => $efectivo,
            'qr' => $qr,
            'total' => round($efectivo + $qrCobrado, 2),
            // Los gastos y retiros en efectivo desde el último cierre (V4, parte 4c)
            'salidas' => (float) $cuenta['salidas'],
            'cambio' => $cambio['monto'],
            'cambio_de' => $cambio['de'],
            // Sin el cambio anotado, es solo lo cobrado en efectivo: la pantalla dice que falta sumarlo
            'en_caja' => (float) $cuenta['efectivo_esperado'],
            'hoy' => self::hoy(),
        ];
    }

    /** El cambio que anotó un administrador para antes del primer cierre. Sin anotar, null. */
    public static function cambioAnotado(): ?float
    {
        $anotado = Ajuste::obtener(self::claveCambio());

        return is_array($anotado) && is_numeric($anotado['monto'] ?? null)
            ? round((float) $anotado['monto'], 2)
            : null;
    }

    /** ¿El cambio se anota a mano? Solo antes del primer cierre: después lo dice cada cierre (lo que quedó en la caja). */
    public static function seAnotaElCambio(): bool
    {
        return CierreCaja::ultimo() === null;
    }

    /**
     * Dónde se guarda el cambio de esta caja (V4, parte 4c: una caja por sucursal). El de la principal sigue en
     * `caja.cambio`, como antes; el de otra sucursal, en `caja.cambio.<número>`.
     */
    public static function claveCambio(): string
    {
        $sucursal = Sucursales::deLaCaja();

        return $sucursal === null || $sucursal === Sucursales::idPrincipal() ? self::CLAVE_CAMBIO : self::CLAVE_CAMBIO . '.' . $sucursal;
    }

    /**
     * Anota (o corrige) el cambio de la caja. Devuelve false si ya hay un cierre: desde ahí el cambio no se escribe,
     * sale del cierre. Guardar el mismo monto no anota nada en la bitácora.
     */
    public static function anotarCambio(float $monto): bool
    {
        if (! self::seAnotaElCambio()) {
            return false;
        }

        $nuevo = round(min(max($monto, 0), self::CAMBIO_MAXIMO), 2);
        $antes = self::cambioAnotado();

        if ($antes !== null && abs($antes - $nuevo) < 0.005) {
            return true;
        }

        Ajuste::guardar(self::claveCambio(), [
            'monto' => $nuevo,
            'por' => auth()->user()?->name,
            'cuando' => now()->toDateTimeString(),
        ]);

        Bitacora::anotar('ajustes', $antes === null ? 'Anotó el cambio de la caja' : 'Corrigió el cambio de la caja', null, array_values(array_filter([
            $antes === null
                ? Bitacora::dato('Cambio', self::bs($nuevo))
                : Bitacora::cambio('Cambio', self::bs($antes), self::bs($nuevo)),
            // De qué caja, solo si hay más de una sucursal atendiendo
            Sucursales::hayVarias() ? Bitacora::dato('Sucursal', Sucursales::nombreDe(Sucursales::deLaCaja())) : null,
        ])));

        return true;
    }

    /** "Bs 174", "Bs 18.50" y, si la cuenta da negativa (más devoluciones que cobros), "Bs −10". */
    public static function bs(float $monto): string
    {
        return str_replace('Bs -', 'Bs −', CobroDomicilio::bs(round($monto, 2)));
    }

    /**
     * El cambio y de dónde sale, en palabras.
     *
     * @return array{monto: float|null, de: string}
     */
    private static function cambio(?CierreCaja $ultimo): array
    {
        if ($ultimo !== null) {
            return ['monto' => (float) $ultimo->fondo_final, 'de' => 'Lo que quedó en la caja en el último cierre.'];
        }

        $monto = self::cambioAnotado();

        if ($monto === null) {
            return ['monto' => null, 'de' => 'Todavía no está anotado.'];
        }

        $anotado = (array) Ajuste::obtener(self::claveCambio());
        $por = trim((string) ($anotado['por'] ?? '')) ?: 'un administrador';
        $cuando = filled($anotado['cuando'] ?? null) ? ' ' . self::dia(Carbon::parse($anotado['cuando'])) : '';

        return ['monto' => $monto, 'de' => "Lo anotó {$por}{$cuando}. Vale hasta el primer cierre de caja."];
    }

    /** Desde cuándo cuenta, en una frase. */
    private static function desde(?CierreCaja $ultimo, array $cuenta): string
    {
        $hayCobros = (int) $cuenta['movimientos'] > 0;

        if ($ultimo !== null) {
            $cierre = 'el último cierre de caja, ' . self::dia($ultimo->created_at) . ' a las ' . $ultimo->created_at->format('H:i')
                . (filled($ultimo->user_nombre) ? " (lo hizo {$ultimo->user_nombre})" : '');

            return $hayCobros ? "Desde {$cierre}." : "Sin cobros desde {$cierre}.";
        }

        if (! $hayCobros) {
            return 'Todavía no hay cobros en el libro de caja.';
        }

        return 'Desde el primer cobro, ' . self::dia(Carbon::parse($cuenta['primer_fecha']))
            . '. Todavía no se hizo ningún cierre de caja.';
    }

    /**
     * Lo cobrado hoy, antes o después de un cierre: para tener a mano cómo va el día.
     *
     * @return array{efectivo: float, qr: float, movimientos: int}
     */
    private static function hoy(): array
    {
        $dia = today()->toDateString();

        // Lo cobrado: de esta caja y sin las salidas, que no son cobros
        $filas = Movimiento::query()
            ->deLaCaja(Sucursales::deLaCaja())
            ->whereNotIn('tipo', Movimiento::SALIDAS)
            ->entreFechas($dia, $dia)
            ->selectRaw('metodo, COUNT(*) as n, SUM(monto) as total')
            ->groupBy('metodo')
            ->get();

        $hoy = ['efectivo' => 0.0, 'qr' => 0.0, 'movimientos' => 0];

        foreach ($filas as $fila) {
            $hoy['movimientos'] += (int) $fila->n;

            if (in_array($fila->metodo, ['efectivo', 'qr'], true)) {
                $hoy[$fila->metodo] = round($hoy[$fila->metodo] + (float) $fila->total, 2);
            }
        }

        return $hoy;
    }

    /** "hoy", "ayer", "el 19 de noviembre" o, de otro año, "el 19 de noviembre de 2025". */
    private static function dia(CarbonInterface $fecha): string
    {
        if ($fecha->isToday()) {
            return 'hoy';
        }

        if ($fecha->isYesterday()) {
            return 'ayer';
        }

        return 'el ' . Domicilio::fechaLegible($fecha) . ($fecha->isSameYear(now()) ? '' : ' de ' . $fecha->year);
    }
}
