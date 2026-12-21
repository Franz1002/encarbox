<?php

namespace App\Services;

use App\Models\Package;
use App\Models\ResumenEnviado;
use App\Models\User;
use App\Models\Vendedor;
use App\Support\Telefono;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * El resumen del mes de un vendedor (lo eligió Franz el 20 de noviembre): los paquetes que nos dejó ese mes, por el
 * día en que se registraron, y cómo van ahora: cuántos se entregaron (en la oficina y a domicilio), cuántos están
 * por entregar, cuántos pasaron el plazo de custodia y el almacenaje que pagó él al dejarlos (App\Services\
 * PagoRemitente). Sin nombres ni celulares de sus clientes: solo cantidades.
 *
 * Va en su página (encarbox.org/v/…: este mes y el anterior) y, cuando el personal quiere, por WhatsApp: en
 * Vendedores, «Resumen del mes» elige el mes, muestra el mensaje tal cual, lo abre en el WhatsApp de la oficina
 * (wa.me, gratis: no es una plantilla de Meta) y «Ya se lo envié» anota quién y cuándo.
 */
final class ResumenDelMes
{
    /** Cuántos meses se pueden elegir en Vendedores, contando el de ahora. */
    public const MESES = 12;

    /**
     * Lo de un mes. Los paquetes cuentan por el día en que nos los dejó, y su estado es el de ahora: el resumen de
     * un mes pasado cambia solo mientras le queden paquetes por entregar.
     *
     * @return array{mes: CarbonImmutable, actual: bool, dejados: int, entregados: int, en_oficina: int, a_domicilio: int, por_entregar: int, vencidos: int, devueltos: int, pagados: int, pagado: float}
     */
    public static function de(Vendedor $vendedor, CarbonInterface $mes): array
    {
        $inicio = CarbonImmutable::instance($mes)->startOfMonth();

        $paquetes = $vendedor->paquetes()
            ->whereBetween('created_at', [$inicio, $inicio->endOfMonth()])
            ->get(['id', 'estado', 'domicilio', 'remitente_pago']);

        $entregados = $paquetes->where('estado', 'entregado');

        // Lo que pagó al dejarlos: si el administrador lo quitó porque se marcó por error, ya está en 0
        $pagaron = $paquetes->filter(fn (Package $p): bool => (float) $p->remitente_pago > 0);

        return [
            'mes' => $inicio,
            'actual' => $inicio->isSameMonth(now()),
            'dejados' => $paquetes->count(),
            'entregados' => $entregados->count(),
            'en_oficina' => $entregados->filter(fn (Package $p): bool => ! $p->domicilio)->count(),
            'a_domicilio' => $entregados->filter(fn (Package $p): bool => (bool) $p->domicilio)->count(),
            'por_entregar' => $paquetes->whereIn('estado', ['pendiente', Package::EN_CAMINO])->count(),
            'vencidos' => $paquetes->where('estado', 'abandonado')->count(),
            // Los que se le devolvieron porque su cliente canceló (App\Services\DevolucionRemitente)
            'devueltos' => $paquetes->where('estado', 'devuelto')->count(),
            'pagados' => $pagaron->count(),
            'pagado' => round((float) $pagaron->sum(fn (Package $p): float => (float) $p->remitente_pago), 2),
        ];
    }

    /**
     * Lo de su página: este mes y el anterior. El anterior, solo si ese mes nos dejó algo (al que empezó este mes no
     * le sirve un cero); y nada, si tampoco nos dejó nada este mes.
     *
     * @return list<array>
     */
    public static function paraSuPagina(Vendedor $vendedor): array
    {
        $actual = self::de($vendedor, now());
        $anterior = self::de($vendedor, now()->startOfMonth()->subMonth());

        if ($anterior['dejados'] === 0) {
            return $actual['dejados'] > 0 ? [$actual] : [];
        }

        return [$actual, $anterior];
    }

    /**
     * Los meses que se pueden elegir en Vendedores: los de los últimos 12 en que nos dejó algún paquete, el más nuevo
     * primero ('2026-11' => 'Noviembre, hasta hoy').
     *
     * @return array<string, string>
     */
    public static function meses(Vendedor $vendedor): array
    {
        return $vendedor->paquetes()
            ->where('created_at', '>=', now()->startOfMonth()->subMonths(self::MESES - 1))
            ->pluck('created_at')
            ->map(fn ($fecha): string => Carbon::parse($fecha)->format('Y-m'))
            ->unique()
            ->sortDesc()
            ->mapWithKeys(fn (string $mes): array => [$mes => self::etiqueta(self::desde($mes))])
            ->all();
    }

    /**
     * El que viene elegido: el mes pasado, que ya terminó, si nos dejó algo ese mes; si no, el más nuevo que tenga
     * paquetes. Null si no hay ninguno.
     *
     * @param  array<string, string>  $meses
     */
    public static function sugerido(array $meses): ?string
    {
        $pasado = now()->startOfMonth()->subMonth()->format('Y-m');

        return array_key_exists($pasado, $meses) ? $pasado : array_key_first($meses);
    }

    /** '2026-11' → el 1 de noviembre de 2026, o null si no tiene esa forma. */
    public static function desde(?string $mes): ?CarbonImmutable
    {
        if ($mes === null || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes)) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m', $mes, config('app.timezone'));
    }

    /** "noviembre", con el año cuando no es el de ahora ("diciembre de 2025"). */
    public static function nombreMes(CarbonInterface $mes): string
    {
        $mes = Carbon::instance($mes)->locale('es');

        return $mes->isoFormat('MMMM') . ($mes->isCurrentYear() ? '' : ' de ' . $mes->year);
    }

    /** "Noviembre, hasta hoy" para el de ahora; "Octubre" para los demás. */
    public static function etiqueta(CarbonInterface $mes): string
    {
        return Str::ucfirst(self::nombreMes($mes)) . ($mes->isSameMonth(now()) ? ', hasta hoy' : '');
    }

    /**
     * Lo que se le escribe por WhatsApp, de "usted": los números en renglones, para leerlos de un vistazo, y lo que
     * es cero no va. Con su enlace, para que vea el detalle. Null si ese mes no nos dejó paquetes.
     */
    public static function mensaje(Vendedor $vendedor, array $resumen): ?string
    {
        if ($resumen['dejados'] === 0) {
            return null;
        }

        $nombre = trim((string) $vendedor->nombre);
        $saludo = 'Hola' . ($nombre !== '' && $nombre !== 'Sin nombre' ? ", {$nombre}" : '') . '.';
        $mes = self::nombreMes($resumen['mes']) . ($resumen['actual'] ? ', hasta hoy' : '');

        $renglones = ['• Paquetes que nos dejó: ' . $resumen['dejados']];

        if ($resumen['entregados'] > 0) {
            $donde = match (true) {
                $resumen['en_oficina'] > 0 && $resumen['a_domicilio'] > 0 => " ({$resumen['en_oficina']} en la oficina y {$resumen['a_domicilio']} a domicilio)",
                $resumen['a_domicilio'] > 0 => ' (a domicilio)',
                default => ' (en la oficina)',
            };

            $renglones[] = '• Entregados: ' . $resumen['entregados'] . $donde;
        }

        if ($resumen['por_entregar'] > 0) {
            $renglones[] = '• Por entregar: ' . $resumen['por_entregar'];
        }

        if ($resumen['vencidos'] > 0) {
            $renglones[] = '• Pasaron el plazo de custodia: ' . $resumen['vencidos'];
        }

        if ($resumen['devueltos'] > 0) {
            $renglones[] = '• Se los devolvimos: ' . $resumen['devueltos'];
        }

        if ($resumen['pagado'] > 0) {
            $renglones[] = '• Almacenaje que pagó al dejarlos: ' . CobroDomicilio::bs($resumen['pagado'])
                . ' (' . ($resumen['pagados'] === 1 ? '1 paquete' : $resumen['pagados'] . ' paquetes') . ')';
        }

        return "{$saludo} Le escribimos de Encarbox con su resumen de {$mes}:\n"
            . implode("\n", $renglones) . "\n"
            . 'Puede ver cómo van sus paquetes en su enlace: ' . $vendedor->url() . "\n"
            . '¡Gracias por confiar en nosotros!';
    }

    /** El WhatsApp de la oficina con el mensaje ya escrito (wa.me, gratis). Null si su celular no sirve o no hay mensaje. */
    public static function enlaceWhatsapp(Vendedor $vendedor, ?string $mensaje): ?string
    {
        $numero = Telefono::paraWhatsapp($vendedor->telefono);

        return $numero !== null && $mensaje !== null ? 'https://wa.me/' . $numero . '?text=' . rawurlencode($mensaje) : null;
    }

    /**
     * "Ya se lo envié": quién y cuándo, por mes; si lo envían otra vez, queda la última. El mensaje lleva su enlace:
     * si todavía no se lo habían enviado, queda anotado también (así «Su enlace» deja de decir que falta).
     */
    public static function anotarEnvio(Vendedor $vendedor, CarbonInterface $mes, User $quien): void
    {
        ResumenEnviado::query()->updateOrCreate(
            ['vendedor_id' => $vendedor->getKey(), 'mes' => $mes->format('Y-m')],
            ['enviado_at' => now(), 'enviado_por' => $quien->getKey()],
        );

        if ($vendedor->enlace_enviado_at === null) {
            EnlaceVendedor::anotarEnvio($vendedor, $quien);
        }
    }

    /** "Se lo envió Ana el 3 de diciembre a las 10:15", o null si el de ese mes todavía no. */
    public static function enviado(Vendedor $vendedor, CarbonInterface $mes): ?string
    {
        $envio = ResumenEnviado::query()
            ->with('enviadoPor:id,name')
            ->where('vendedor_id', $vendedor->getKey())
            ->where('mes', $mes->format('Y-m'))
            ->first();

        if ($envio === null) {
            return null;
        }

        $cuando = Carbon::parse($envio->enviado_at);
        $fecha = 'el ' . EnlaceVendedor::fecha($cuando) . ' a las ' . $cuando->format('H:i');
        $quien = $envio->enviadoPor?->name;

        return filled($quien) ? "Se lo envió {$quien} {$fecha}" : "Se le envió {$fecha}";
    }
}
