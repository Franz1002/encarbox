<?php

namespace App\Services;

use App\Models\Package;
use App\Models\User;
use App\Support\Domicilio;
use App\Support\Telefono;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Paquetes de "Retiro en oficina" que llevan 7 días o más sin que el destinatario venga a recogerlos.
 *
 * Lo decidió Franz (parte 5 del plan del 17 de noviembre, "operación"): sin plantillas nuevas de Meta, que
 * se pagan por mensaje. El sistema solo lo avisa en el panel, con un número rojo al lado de "Retiro en
 * oficina", y el personal le escribe al destinatario desde el WhatsApp de la oficina con un enlace wa.me
 * (gratis) que abre el mensaje ya escrito. Después toca "Ya le escribí": queda quién y cuándo, y el paquete
 * deja de contarse. Es un solo recordatorio por paquete: no vuelve a avisar.
 *
 * El mensaje no dice cuánto lleva de almacenaje, también a pedido de Franz: eso se ve al retirar.
 */
final class PaquetesSinRecoger
{
    /** A los cuántos días se le escribe. Son los días que lleva en la oficina donde se recoge (Package::diasEnOficina). */
    public const DIAS = 7;

    /**
     * Lo registrado antes de este momento ya lleva 7 días: el comienzo del día de hace 6 días. Se cuentan
     * días del calendario, como en la columna "Días": lo registrado el 11 de noviembre, a la hora que sea,
     * cumple 7 días el 18.
     */
    public static function limite(): Carbon
    {
        return now()->startOfDay()->subDays(self::DIAS - 1);
    }

    /** Deja en la consulta los paquetes de "Retiro en oficina" con 7 días o más, se les haya escrito o no. */
    public static function filtrar(Builder $consulta): Builder
    {
        return $consulta
            ->where('estado', 'pendiente')
            ->where('domicilio', false)
            // Una devolución a la vendedora tiene su propio aviso (App\Services\DevolucionesVendedora)
            ->where('devolucion_vendedora', false)
            // Desde que llegó, si viajó desde otra sucursal (Package::enOficinaDesde)
            ->enOficinaDesdeAntesDe(self::limite());
    }

    /** A cuántos falta escribirles: el número rojo del menú. */
    public static function cuantos(): int
    {
        return self::filtrar(Package::query())->whereNull('recordatorio_at')->count();
    }

    /** ¿Lleva 7 días o más en la oficina, esperando que lo recojan? */
    public static function lleva(Package $paquete): bool
    {
        return $paquete->estado === 'pendiente'
            && ! $paquete->domicilio
            && ! $paquete->devolucion_vendedora
            && $paquete->diasEnOficina() >= self::DIAS;
    }

    /** ¿Hay que escribirle? Lleva 7 días o más y nadie anotó todavía que le escribió. */
    public static function falta(Package $paquete): bool
    {
        return self::lleva($paquete) && $paquete->recordatorio_at === null;
    }

    /**
     * El mensaje para el destinatario, como lo aprobó Franz el 18 de noviembre:
     * "Hola, María. Le escribimos de Encarbox: su paquete ENB-K3A7UV sigue en nuestra oficina desde el
     * 11 de noviembre. Puede recogerlo de lunes a viernes de 8:00 a 19:00 y los sábados de 7:00 a 17:00, con
     * este número de paquete y su celular. Si prefiere que se lo llevemos, responda a este mensaje. Puede ver
     * su paquete aquí: https://encarbox.org/seguimiento/ENB-K3A7UV ¡Gracias!"
     * (el enlace al seguimiento lo agregó el mismo día, con la página: App\Services\SeguimientoPaquete).
     *
     * El nombre va como está registrado, igual que en los mensajes del cobro (CobroDomicilio).
     */
    public static function mensaje(Package $paquete): string
    {
        return 'Hola, ' . trim((string) $paquete->destinatario_nombre) . '. '
            . 'Le escribimos de Encarbox: su paquete ' . $paquete->codigo . ' sigue en nuestra oficina desde el '
            . Domicilio::fechaLegible($paquete->enOficinaDesde()) . '. '
            . 'Puede recogerlo ' . self::horario() . ', con este número de paquete y su celular. '
            . 'Si prefiere que se lo llevemos, responda a este mensaje. '
            . 'Puede ver su paquete aquí: ' . SeguimientoPaquete::enlace($paquete) . ' ¡Gracias!';
    }

    /**
     * El horario dentro de la oración: "de lunes a viernes de 8:00 a 19:00 y los sábados de 7:00 a 17:00".
     * Sale de los tramos del sitio (config/encarbox.php, sitio.horarios): si cambia el horario, cambia el
     * mensaje. Un rango de días va con "de" ("de lunes a viernes"); los demás, con "los" ("los sábados").
     */
    public static function horario(): string
    {
        $tramos = [];

        foreach ((array) config('encarbox.sitio.horarios', []) as $tramo) {
            $dias = Str::lcfirst(trim((string) ($tramo['dias'] ?? '')));
            $horas = trim((string) ($tramo['horas'] ?? ''));

            if ($dias !== '' && $horas !== '') {
                $tramos[] = (str_contains($dias, ' a ') ? 'de ' : 'los ') . $dias . ' ' . $horas;
            }
        }

        return $tramos !== [] ? Arr::join($tramos, ', ', ' y ') : 'en nuestro horario de atención';
    }

    /**
     * El enlace que abre WhatsApp con el mensaje ya escrito para el destinatario: en el celular, la app;
     * en la computadora, WhatsApp Web. Sale desde el WhatsApp de quien lo toca. Null sin un celular que sirva.
     */
    public static function enlace(Package $paquete): ?string
    {
        $numero = Telefono::paraWhatsapp($paquete->destinatario_telefono);

        return $numero !== null ? 'https://wa.me/' . $numero . '?text=' . rawurlencode(self::mensaje($paquete)) : null;
    }

    /**
     * Anota que se le escribió ("Ya le escribí"): quién y cuándo. Desde ese momento el paquete deja de contarse.
     *
     * Revisa y anota en una sola consulta: si dos personas tocan a la vez, queda anotada solo la primera.
     * Devuelve false si ya estaba anotado o si el paquete ya no espera en la oficina (se entregó, pasó a
     * domicilio); en los dos casos no cambia nada.
     */
    public static function anotar(Package $paquete, User $quien): bool
    {
        $anotados = self::filtrar(Package::query())
            ->whereKey($paquete->getKey())
            ->whereNull('recordatorio_at')
            ->update(['recordatorio_at' => now(), 'recordatorio_por' => $quien->getKey()]);

        $paquete->refresh();

        return $anotados > 0;
    }

    /**
     * Quién le escribió y cuándo: "Le escribió Ana el 18 de noviembre" (con la hora: "… a las 14:52").
     * Null si todavía no se le escribió.
     */
    public static function escrito(Package $paquete, bool $conHora = false): ?string
    {
        if ($paquete->recordatorio_at === null) {
            return null;
        }

        $cuando = Carbon::parse($paquete->recordatorio_at);
        $fecha = 'el ' . self::fecha($cuando) . ($conHora ? ' a las ' . $cuando->format('H:i') : '');
        $quien = $paquete->recordatorioPor?->name;

        return filled($quien) ? "Le escribió {$quien} {$fecha}" : "Se le escribió {$fecha}";
    }

    /** "18 de noviembre", y con el año si no es el de hoy. */
    private static function fecha(CarbonInterface $fecha): string
    {
        return Domicilio::fechaLegible($fecha) . ($fecha->isCurrentYear() ? '' : ' de ' . $fecha->year);
    }
}
