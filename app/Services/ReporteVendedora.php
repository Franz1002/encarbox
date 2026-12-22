<?php

namespace App\Services;

use App\Models\Package;
use App\Models\Vendedor;
use App\Support\Domicilio;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * El reporte de un mes en la página de una vendedora, en «Mi mes», y para descargar en PDF o Excel (22 de diciembre, a
 * pedido de Franz, 1A y 2A). Antes eran las cantidades de este mes y del anterior (ResumenDelMes, que sigue en el
 * mensaje que le manda la oficina).
 *
 * Todo sale de los paquetes que nos dejó ese mes, por el día en que los dejó, y cómo van ahora: por eso los números de
 * cada parte suman lo mismo. Los nombres de sus clientes van; sus celulares no, porque un archivo se reenvía fácil. El
 * único monto es lo que pagó ella. No dice cuánto vendió: el sistema no sabe el precio de sus productos.
 */
final class ReporteVendedora
{
    /** Con menos entregas que estas, un promedio de días no dice nada. */
    public const MINIMO_PARA_PROMEDIO = 3;

    /** Cuántos de los que esperan se muestran aparte: los que más llevan. Todos están en la lista del mes. */
    public const ESPERAN = 10;

    /** Cuántos de sus mejores clientes se muestran. */
    public const CLIENTES = 5;

    /** El mes que se muestra si no elige: este o, si no dejó nada, el último en que dejó algo. Null si nunca dejó. */
    public static function mesInicial(Vendedor $vendedor): ?CarbonImmutable
    {
        $ultimo = $vendedor->paquetes()->max('created_at');

        return $ultimo === null ? null : CarbonImmutable::parse($ultimo)->startOfMonth();
    }

    /** El de ese mes. */
    public static function de(Vendedor $vendedor, CarbonInterface $mes): array
    {
        $inicio = CarbonImmutable::instance($mes)->startOfMonth();
        $anterior = $inicio->subMonth();
        // El mes en curso se compara con el anterior hasta el mismo día: contra el mes entero siempre saldría perdiendo
        $hasta = $inicio->isSameMonth(now())
            ? $anterior->addDays(min(now()->day, $anterior->daysInMonth) - 1)->endOfDay()
            : $anterior->endOfMonth();

        return self::armar(
            $vendedor->paquetes()
                ->whereBetween('created_at', [$inicio, $inicio->endOfMonth()])
                ->with('sucursal:id,nombre')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get(),
            $inicio,
            $vendedor->paquetes()->whereBetween('created_at', [$anterior, $hasta])->count(),
            (string) $vendedor->telefono,
        );
    }

    /**
     * Con los paquetes ya buscados, los más nuevos primero (también los inventados de App\Services\SimuladorVendedora).
     *
     * @param  Collection<int, Package>  $paquetes
     */
    public static function armar(Collection $paquetes, CarbonImmutable $mes, int $antes, string $suCelular = ''): array
    {
        $entregados = $paquetes->where('estado', 'entregado');
        $aDomicilio = $entregados->filter(fn (Package $p): bool => (bool) $p->domicilio)->count();
        $pagaron = $paquetes->filter(fn (Package $p): bool => (float) $p->remitente_pago > 0);
        $total = $paquetes->count();

        return [
            'mes' => $mes,
            'actual' => $mes->isSameMonth(now()),
            'dejados' => $total,
            'entregados' => $entregados->count(),
            'porcentaje' => $total > 0 ? (int) floor($entregados->count() * 100 / $total) : 0,
            'por_entregar' => $paquetes->whereIn('estado', ['pendiente', Package::EN_CAMINO])->count(),
            'vencidos' => $paquetes->where('estado', 'abandonado')->count(),
            'devueltos' => $paquetes->where('estado', 'devuelto')->count(),
            'enviados' => $paquetes->where('estado', EnvioAOtroLugar::ESTADO)->count(),
            'en_oficina' => $entregados->count() - $aDomicilio,
            'a_domicilio' => $aDomicilio,
            'pagado' => round((float) $pagaron->sum(fn (Package $p): float => (float) $p->remitente_pago), 2),
            'pagados' => $pagaron->count(),
            'comparacion' => self::comparacion($total, $antes, $mes),
            'dias' => self::diasEnRecoger($entregados),
            'semanas' => self::semanas($paquetes, $mes),
            'clientes' => self::clientes($paquetes, $suCelular),
            'por_atender' => self::porAtender($paquetes),
            'paquetes' => $paquetes->values(),
        ];
    }

    /** «8 más que en noviembre hasta el día 22», o null si el mes anterior no dejó nada. */
    private static function comparacion(int $ahora, int $antes, CarbonImmutable $mes): ?string
    {
        if ($antes === 0) {
            return null;
        }

        $anterior = $mes->subMonth();
        $cuando = ResumenDelMes::nombreMes($anterior)
            . ($mes->isSameMonth(now()) ? ' hasta el día ' . min(now()->day, $anterior->daysInMonth) : '');

        return match (true) {
            $ahora > $antes => ($ahora - $antes) . " más que en {$cuando}",
            $ahora < $antes => ($antes - $ahora) . " menos que en {$cuando}",
            default => "Los mismos que en {$cuando}",
        };
    }

    /**
     * Cuántos días tardan sus clientes en recoger en la oficina, en promedio, desde que el paquete los espera ahí. Lo que
     * va a domicilio no: ese día lo ponemos nosotros. Null si son muy pocos para un promedio.
     */
    private static function diasEnRecoger(Collection $entregados): ?float
    {
        $dias = $entregados
            ->filter(fn (Package $p): bool => ! $p->domicilio && $p->fecha_entrega !== null)
            ->map(fn (Package $p): int => max(0, (int) $p->enOficinaDesde()->copy()->startOfDay()->diffInDays(Carbon::parse($p->fecha_entrega)->startOfDay())));

        return $dias->count() >= self::MINIMO_PARA_PROMEDIO ? round((float) $dias->avg(), 1) : null;
    }

    /** «el mismo día», «1 día» o «2,5 días». */
    public static function enDias(float $dias): string
    {
        return match (true) {
            $dias < 0.5 => 'el mismo día',
            $dias === 1.0 => '1 día',
            default => str_replace('.', ',', (string) $dias) . ' días',
        };
    }

    /**
     * Semana por semana (de lunes a domingo, dentro del mes): cuántos dejó y cuántos de esos ya se entregaron. Del mes en
     * curso, hasta esta semana.
     *
     * @return list<array{texto: string, dejados: int, entregados: int}>
     */
    private static function semanas(Collection $paquetes, CarbonImmutable $mes): array
    {
        $semanas = [];
        $fin = $mes->isSameMonth(now()) ? CarbonImmutable::now()->endOfDay() : $mes->endOfMonth();

        for ($desde = $mes; $desde->lte($fin); $desde = $hasta->addDay()->startOfDay()) {
            $hasta = $desde->endOfWeek(CarbonInterface::SUNDAY);
            $hasta = $hasta->gt($mes->endOfMonth()) ? $mes->endOfMonth() : $hasta;
            $suyos = $paquetes->filter(fn (Package $p): bool => $p->created_at->betweenIncluded($desde, $hasta));
            $semanas[] = [
                'texto' => $desde->day === $hasta->day ? "El {$desde->day}" : "Del {$desde->day} al {$hasta->day}",
                'dejados' => $suyos->count(),
                'entregados' => $suyos->where('estado', 'entregado')->count(),
            ];
        }

        return $semanas;
    }

    /**
     * A quiénes les envió más ese mes, uno por celular y con el último nombre. Solo desde dos paquetes: una lista de gente
     * con uno cada uno no dice nada. Las devoluciones que le guardamos van a su propio celular: no cuentan.
     *
     * @return list<array{nombre: string, paquetes: int}>
     */
    private static function clientes(Collection $paquetes, string $suCelular): array
    {
        return $paquetes
            ->filter(fn (Package $p): bool => filled($p->destinatario_telefono) && $p->destinatario_telefono !== $suCelular)
            ->groupBy('destinatario_telefono')
            ->filter(fn (Collection $suyos): bool => $suyos->count() > 1)
            ->sortBy([fn (Collection $a, Collection $b): int => $b->count() <=> $a->count(),
                fn (Collection $a, Collection $b): int => strcmp(Str::ascii((string) $a->first()->destinatario_nombre), Str::ascii((string) $b->first()->destinatario_nombre))])
            ->take(self::CLIENTES)
            ->map(fn (Collection $suyos): array => ['nombre' => trim((string) $suyos->first()->destinatario_nombre), 'paquetes' => $suyos->count()])
            ->values()
            ->all();
    }

    /**
     * Los que siguen esperando a su cliente en la oficina, el que más lleva primero. Con «recordar», si ya son los días en
     * que conviene escribirle (EnlaceVendedor::DIAS_PARA_RECORDAR).
     *
     * @return list<array{paquete: Package, dias: int, texto: string, recordar: bool}>
     */
    private static function porAtender(Collection $paquetes): array
    {
        return $paquetes
            ->filter(fn (Package $p): bool => PaqueteDelVendedor::esperaASuCliente($p) && ! $p->devolucion_vendedora)
            ->map(function (Package $p): array {
                $dias = (int) $p->enOficinaDesde()->copy()->startOfDay()->diffInDays(now()->startOfDay());

                return [
                    'paquete' => $p,
                    'dias' => $dias,
                    'texto' => match (true) {
                        $dias === 0 => 'Llegó hoy',
                        $dias === 1 => 'Espera desde ayer',
                        default => "Espera hace {$dias} días",
                    },
                    'recordar' => $dias >= EnlaceVendedor::DIAS_PARA_RECORDAR || $p->domicilio_estado === 'no_estaba',
                ];
            })
            ->sortByDesc('dias')
            ->values()
            ->all();
    }

    /** «Entregado el 21 de diciembre» o su estado de ahora, corto, para la lista. */
    public static function comoVa(Package $p): string
    {
        if ($p->estado === 'entregado' && $p->fecha_entrega !== null) {
            return 'Entregado el ' . Domicilio::fechaLegible(Carbon::parse($p->fecha_entrega));
        }

        return EnlaceVendedor::estado($p)[0];
    }

    /** «Reporte-tienda-sol-2026-12»: el nombre del archivo, sin la extensión. */
    public static function archivo(Vendedor $vendedor, CarbonInterface $mes): string
    {
        return 'Reporte-' . (Str::slug((string) $vendedor->nombre) ?: 'encarbox') . '-' . $mes->format('Y-m');
    }
}
