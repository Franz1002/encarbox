<?php

namespace App\Services;

use App\Support\Domicilio;
use Illuminate\Support\Carbon;

/**
 * Cómo le fue al respaldo de cada noche (scripts/hosting/respaldo-encarbox.sh), que lo deja en
 * storage/app/respaldo.json: {"ok", "fecha", "paso", "ultimo_bueno", ...}.
 *
 * Un respaldo que falla en silencio es como no tener respaldo: si el de anoche falló, o si pasan más de
 * 30 horas sin uno bueno (la tarea programada dejó de correr), el panel se lo avisa al superusuario, arriba
 * de todas las pantallas. Mientras los respaldos no se activen (el archivo no existe), no avisa nada.
 */
final class EstadoRespaldo
{
    /** Lo que dejó el último respaldo, o null si nunca corrió (o el archivo no se entiende). */
    public static function ultimo(): ?array
    {
        $ruta = (string) config('encarbox.respaldo.estado');

        if ($ruta === '' || ! is_file($ruta)) {
            return null;
        }

        $datos = json_decode((string) @file_get_contents($ruta), true);

        return is_array($datos) ? $datos : null;
    }

    /**
     * Cuándo fue el último respaldo bueno, o null si no hay ninguno. Si el último falló, es el de antes: ese
     * sigue en el Drive. Lo usa `datos:vaciar-pruebas`, que no borra nada sin un respaldo recién hecho.
     */
    public static function ultimoBueno(): ?Carbon
    {
        return self::fecha(self::ultimo()['ultimo_bueno'] ?? null);
    }

    /**
     * Qué avisar, o null si está todo bien.
     *
     * @return array{titulo: string, lineas: array<int, string>}|null
     */
    public static function aviso(): ?array
    {
        $estado = self::ultimo();

        if ($estado === null) {
            return null;
        }

        $bueno = self::fecha($estado['ultimo_bueno'] ?? null);
        $horas = (int) config('encarbox.respaldo.horas_sin_respaldo', 30);
        $fallo = ($estado['ok'] ?? false) !== true;

        if (! $fallo && $bueno !== null && $bueno->gt(now()->subHours($horas))) {
            return null;
        }

        $ultimoBueno = $bueno !== null
            ? 'El último respaldo bueno es del ' . self::cuando($bueno) . '.'
            : 'Todavía no hay ningún respaldo bueno.';

        if ($fallo) {
            $cuando = self::fecha($estado['fecha'] ?? null);

            return [
                'titulo' => 'El último respaldo falló',
                'lineas' => array_values(array_filter([
                    'Falló al ' . ($estado['paso'] ?? 'empezar') . ($cuando ? ', el ' . self::cuando($cuando) : '') . '.',
                    $ultimoBueno,
                    'En el hosting, mira lo que dice ~/respaldos.log.',
                ])),
            ];
        }

        return [
            'titulo' => $bueno !== null ? 'No hay un respaldo nuevo desde hace ' . self::cuantoHace($bueno) : 'No se sabe de cuándo es el último respaldo',
            'lineas' => [
                $ultimoBueno,
                'Revisa la tarea programada del hosting (hPanel → Avanzado → Cron Jobs) y ~/respaldos.log.',
            ],
        ];
    }

    /** "17 de noviembre a las 03:17" */
    public static function cuando(Carbon $fecha): string
    {
        $local = $fecha->copy()->setTimezone(config('app.timezone'));

        return Domicilio::fechaLegible($local) . ' a las ' . $local->format('H:i');
    }

    /** "31 horas", "3 días" */
    private static function cuantoHace(Carbon $fecha): string
    {
        $horas = (int) floor($fecha->diffInHours(now(), true));

        return $horas < 48 ? "{$horas} horas" : (int) floor($horas / 24) . ' días';
    }

    private static function fecha(mixed $valor): ?Carbon
    {
        if (! is_string($valor) || trim($valor) === '') {
            return null;
        }

        try {
            return Carbon::parse($valor);
        } catch (\Throwable) {
            return null;
        }
    }
}
