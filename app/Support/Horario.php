<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * El horario de atención, para lo que el sistema decide solo: con la oficina cerrada los avisos al celular no
 * suenan, llegan al abrir (App\Services\Avisos\AvisosCelular). Sale de config('encarbox.sitio.horarios'), el mismo
 * horario que muestra el sitio: si cambia ahí, esto cambia solo. Los feriados no están: esos días los avisos llegan
 * a la hora de siempre.
 */
final class Horario
{
    /** ¿La oficina está abierta en ese momento? Abre a la hora de "abre" y cierra a la de "cierra" (esa ya no cuenta). */
    public static function abierto(CarbonInterface $momento): bool
    {
        $hora = $momento->format('H:i');

        foreach (self::tramos($momento) as [$abre, $cierra]) {
            if ($hora >= $abre && $hora < $cierra) {
                return true;
            }
        }

        return false;
    }

    /** Cuándo abre la oficina desde ese momento: el momento mismo si está abierta. Sin horario anotado, también. */
    public static function apertura(CarbonInterface $momento): Carbon
    {
        $momento = Carbon::instance($momento);

        if (self::abierto($momento)) {
            return $momento->copy();
        }

        for ($dias = 0; $dias <= 7; $dias++) {
            $dia = $momento->copy()->startOfDay()->addDays($dias);

            foreach (self::tramos($dia) as [$abre]) {
                $inicio = $dia->copy()->setTimeFromTimeString($abre);

                if ($inicio->gt($momento)) {
                    return $inicio;
                }
            }
        }

        return $momento->copy();
    }

    /**
     * Los tramos de ese día de la semana, de más temprano a más tarde: [["08:00", "19:00"]].
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function tramos(CarbonInterface $dia): array
    {
        $tramos = [];

        foreach ((array) config('encarbox.sitio.horarios', []) as $horario) {
            if (in_array($dia->englishDayOfWeek, (array) ($horario['semana'] ?? []), true)
                && isset($horario['abre'], $horario['cierra'])) {
                // "8:00" y "08:00" son lo mismo: con el cero adelante se pueden comparar como texto
                $tramos[] = [str_pad((string) $horario['abre'], 5, '0', STR_PAD_LEFT), str_pad((string) $horario['cierra'], 5, '0', STR_PAD_LEFT)];
            }
        }

        usort($tramos, fn (array $a, array $b): int => strcmp($a[0], $b[0]));

        return $tramos;
    }
}
