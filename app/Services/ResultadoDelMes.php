<?php

namespace App\Services;

use App\Models\CierreCaja;
use App\Models\Movimiento;
use App\Services\WhatsApp\CostosWhatsapp;
use App\Support\Permisos;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * El resultado del mes (22 de diciembre, a pedido de Franz): cuánto entró, cuánto se gastó de la caja o del QR y cuánto
 * queda, de la sucursal que se mira (o de todas, el general). Sale del libro de caja por la fecha de cada movimiento,
 * igual que el Excel del contador: los dos dicen lo mismo.
 *
 * No es la ganancia del negocio, y por eso no la llama así: los sueldos y otros pagos se hacen con plata de afuera y los
 * lleva el contador. Aquí va solo la plata que sale de la caja o del QR. Lo que eligió Franz: los retiros se muestran
 * aparte, sin restar (1A); lo ven solo los administradores (2A); y el WhatsApp también aparte, porque lo paga un socio.
 */
final class ResultadoDelMes
{
    /** Desde este día se anotan los gastos y los retiros en el sistema. */
    public const DESDE_LOS_GASTOS = '2026-12-21';

    /** Cuántos meses se comparan abajo, y hasta cuántos atrás se pueden elegir. */
    private const COMPARA = 6;

    private const ATRAS = 24;

    /**
     * @return array{mes: Carbon, entro: array{almacenaje: float, domicilios: float, ajustes: float, total: float}, gastos: array, gastos_total: float, queda: float, retiros: array, retiros_total: float, whatsapp: ?float, faltan_gastos: ?string}
     */
    public static function de(CarbonInterface $mes): array
    {
        $cuenta = self::cuenta($mes);

        return $cuenta + [
            'mes' => Carbon::instance($mes)->startOfMonth(),
            'whatsapp' => self::whatsapp($mes),
            'faltan_gastos' => self::faltanGastos($mes),
        ];
    }

    /** Lo de cada sucursal, para el general mirando «Todas» con más de una; si no, nada. */
    public static function porSucursal(CarbonInterface $mes): array
    {
        if (Sucursales::filtro() !== null || ! Sucursales::hayVarias()) {
            return [];
        }

        return collect(Sucursales::activas())
            ->map(fn (string $nombre, int $id): array => ['nombre' => $nombre] + self::cuenta($mes, $id))
            ->values()
            ->all();
    }

    /**
     * Los últimos meses, el más nuevo primero, para comparar. Solo los que tienen algo.
     *
     * @return array<int, array{clave: string, nombre: string, entro: float, gastos: float, queda: float, faltan_gastos: bool}>
     */
    public static function anteriores(): array
    {
        return collect(array_slice(self::meses(), 0, self::COMPARA, true))
            ->map(function (string $nombre, string $clave): array {
                $mes = self::fecha($clave);
                $c = self::cuenta($mes);

                return [
                    'clave' => $clave,
                    'nombre' => $nombre,
                    'entro' => $c['entro']['total'],
                    'gastos' => $c['gastos_total'],
                    'queda' => $c['queda'],
                    'faltan_gastos' => self::faltanGastos($mes) !== null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Los meses que se pueden elegir: desde el primer movimiento de la caja que se mira hasta este.
     *
     * @return array<string, string> '2026-12' => 'Diciembre, hasta hoy'
     */
    public static function meses(): array
    {
        $primero = Movimiento::query()->min('fecha');
        $desde = $primero !== null ? Carbon::parse($primero)->startOfMonth() : now()->startOfMonth();
        $mes = now()->startOfMonth();
        $meses = [];

        while ($mes->greaterThanOrEqualTo($desde) && count($meses) < self::ATRAS) {
            $meses[$mes->format('Y-m')] = ResumenDelMes::etiqueta($mes);
            $mes = $mes->copy()->subMonth();
        }

        return $meses;
    }

    /** El mes elegido, si es uno de los que se ofrecen; si no, el de ahora. */
    public static function elegido(mixed $clave): Carbon
    {
        return self::fecha(is_string($clave) && array_key_exists($clave, self::meses()) ? $clave : now()->format('Y-m'));
    }

    private static function fecha(string $clave): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $clave . '-01')->startOfDay();
    }

    /** La cuenta de un mes, en la caja que se mira (el filtro del panel) o en la de $sucursal. */
    private static function cuenta(CarbonInterface $mes, ?int $sucursal = null): array
    {
        $desde = Carbon::instance($mes)->startOfMonth();
        $hasta = $desde->copy()->endOfMonth();

        $movimientos = Movimiento::query()
            ->when($sucursal !== null, fn ($q) => $q->deLaCaja($sucursal))
            ->whereBetween('fecha', [$desde, $hasta]);
        $filas = (clone $movimientos)->cobros()->selectRaw('tipo, SUM(monto) as total')->groupBy('tipo')->get();
        $suma = fn (string ...$tipos): float => round((float) $filas->whereIn('tipo', $tipos)->sum(fn ($f): float => (float) $f->total), 2);

        $entro = [
            'almacenaje' => $suma('registro', 'recargo'),
            'domicilios' => $suma('domicilio'),
            'ajustes' => $suma('ajuste'),
            'total' => $suma('registro', 'recargo', 'domicilio', 'ajuste'),
        ];

        $salidas = collect(SalidasCaja::lista($movimientos));
        $gastos = $salidas->where('tipo', 'gasto')->values();
        $gastado = round((float) $gastos->sum('monto'), 2);

        // Los retiros anotados y lo que se sacó al cerrar la caja, que va en el cierre y no en el libro
        $retiros = $salidas->where('tipo', 'retiro')
            ->concat(CierreCaja::query()
                ->when($sucursal !== null, fn ($q) => $q->where('sucursal_id', $sucursal))
                ->whereBetween('created_at', [$desde, $hasta])
                ->where('retiro', '>', 0)
                ->get()
                ->map(fn (CierreCaja $c): array => ['tipo' => 'retiro', 'fecha' => $c->created_at, 'concepto' => 'Al cerrar la caja' . (filled($c->nota) ? ': ' . $c->nota : ''), 'de' => 'efectivo', 'monto' => (float) $c->retiro]))
            ->sortBy('fecha')
            ->values();

        return [
            'entro' => $entro,
            'gastos' => $gastos->all(),
            'gastos_total' => $gastado,
            'queda' => round($entro['total'] - $gastado, 2),
            'retiros' => $retiros->all(),
            'retiros_total' => round((float) $retiros->sum('monto'), 2),
        ];
    }

    /**
     * Lo que cobró Meta ese mes por los WhatsApp, en Bs. Es uno para todas las sucursales: solo lo ve el general mirando
     * «Todas». Null si no le toca verlo, no se usa WhatsApp o no se pudo saber.
     */
    private static function whatsapp(CarbonInterface $mes): ?float
    {
        if (Sucursales::filtro() !== null || ! Permisos::esAdminGeneral() || ! config('encarbox.whatsapp_api_enabled')) {
            return null;
        }

        try {
            return round((float) CostosWhatsapp::delMes(Carbon::instance($mes))['bs'], 2);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Lo que hay que saber de un mes en que los gastos no se anotaban, o se empezaron a anotar a la mitad. */
    private static function faltanGastos(CarbonInterface $mes): ?string
    {
        $inicio = Carbon::instance($mes)->startOfMonth();
        $desde = Carbon::parse(self::DESDE_LOS_GASTOS);

        return match (true) {
            $inicio->greaterThanOrEqualTo($desde) => null,
            $inicio->isSameMonth($desde) => 'Los gastos y retiros se anotan desde el 21 de diciembre: los de antes no están aquí.',
            default => 'Ese mes todavía no se anotaban los gastos ni los retiros.',
        };
    }
}
