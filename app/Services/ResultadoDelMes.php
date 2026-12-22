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
 * El resultado del mes (22 de diciembre, a pedido de Franz): cuánto entró, cuánto se gastó y cuánto quedó, de la sucursal
 * que se mira (o de todas, el general). Sale del libro de caja por la fecha de cada movimiento, igual que el Excel del
 * contador: los dos dicen lo mismo.
 *
 * Lo que eligió Franz: los retiros de los socios no bajan la ganancia, se muestran aparte (1A); lo ven solo los
 * administradores (2A); y lo que cobra Meta por los WhatsApp va aparte y no se resta, porque lo paga un socio y no sale de
 * la caja ni del banco del negocio.
 */
final class ResultadoDelMes
{
    /** Desde este día se anotan los gastos en el sistema: antes no hay, y la ganancia de esos meses sale de más. */
    public const DESDE_LOS_GASTOS = '2026-12-21';

    /** Cuántos meses se comparan abajo, y hasta cuántos atrás se pueden elegir. */
    private const COMPARA = 6;

    private const ATRAS = 24;

    /**
     * @return array{mes: Carbon, entro: array{almacenaje: float, domicilios: float, ajustes: float, total: float}, gastos: array<int, array{categoria: string, monto: float}>, gastos_total: float, ganancia: float, retiros: array{anotados: float, al_cerrar: float, total: float}, whatsapp: ?float, faltan_gastos: ?string}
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
     * @return array<int, array{clave: string, nombre: string, entro: float, gastos: float, ganancia: float, faltan_gastos: bool}>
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
                    'ganancia' => $c['ganancia'],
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

        // La corrección de un gasto o de un retiro cuenta con lo que corrige (Movimiento::esSalida)
        $filas = Movimiento::query()
            ->when($sucursal !== null, fn ($q) => $q->deLaCaja($sucursal))
            ->whereBetween('fecha', [$desde, $hasta])
            ->selectRaw('COALESCE(salida, tipo) as que_es, categoria, SUM(monto) as total')
            ->groupBy('que_es', 'categoria')
            ->get();
        $suma = fn (string ...$tipos): float => round((float) $filas->whereIn('que_es', $tipos)->sum(fn ($f): float => (float) $f->total), 2);

        $entro = [
            'almacenaje' => $suma('registro', 'recargo'),
            'domicilios' => $suma('domicilio'),
            'ajustes' => $suma('ajuste'),
            'total' => $suma('registro', 'recargo', 'domicilio', 'ajuste'),
        ];

        $gastos = $filas->where('que_es', 'gasto')
            ->groupBy(fn ($f): string => Movimiento::CATEGORIAS[$f->categoria] ?? 'Sin categoría')
            ->map(fn ($grupo, string $categoria): array => ['categoria' => $categoria, 'monto' => -round((float) $grupo->sum(fn ($f): float => (float) $f->total), 2)])
            // Uno corregido a 0 no se muestra
            ->filter(fn (array $g): bool => abs($g['monto']) > 0.004)
            ->sortByDesc('monto')
            ->values()
            ->all();
        $gastado = round(array_sum(array_column($gastos, 'monto')), 2);

        // Los retiros anotados y lo que se sacó al cerrar la caja, que va en el cierre y no en el libro
        $anotados = -$suma('retiro');
        $alCerrar = round((float) CierreCaja::query()
            ->when($sucursal !== null, fn ($q) => $q->where('sucursal_id', $sucursal))
            ->whereBetween('created_at', [$desde, $hasta])
            ->sum('retiro'), 2);

        return [
            'entro' => $entro,
            'gastos' => $gastos,
            'gastos_total' => $gastado,
            'ganancia' => round($entro['total'] - $gastado, 2),
            'retiros' => ['anotados' => $anotados + 0.0, 'al_cerrar' => $alCerrar, 'total' => round($anotados + $alCerrar, 2)],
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
            $inicio->isSameMonth($desde) => 'Los gastos se anotan desde el 21 de diciembre: los de antes no están, así que la ganancia de verdad fue menor.',
            default => 'Ese mes los gastos todavía no se anotaban en el sistema: la ganancia de verdad fue menor.',
        };
    }
}
