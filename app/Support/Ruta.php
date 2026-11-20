<?php

namespace App\Support;

/**
 * Orden de visita de las paradas saliendo de la oficina: primero la más cercana,
 * luego la más cercana a esa, y al final se deshacen los cruces (2-opt).
 * Usa la distancia en línea recta; no conoce las calles.
 */
class Ruta
{
    /**
     * @param  array<int|string, array{0: float, 1: float}>  $paradas  [clave => [lat, lng]]
     * @return array<int, int|string>  Las claves en el orden de visita.
     */
    public static function ordenar(array $paradas, float $lat, float $lng): array
    {
        $claves = array_keys($paradas);
        $puntos = array_values($paradas);
        $n = count($puntos);

        if ($n < 2) {
            return $claves;
        }

        // 1. Vecino más cercano, saliendo de la oficina.
        $origen = [$lat, $lng];
        $pendientes = range(0, $n - 1);
        $orden = [];
        $actual = $origen;

        while ($pendientes) {
            $elegido = null;
            $menor = INF;
            foreach ($pendientes as $k => $i) {
                $d = self::km($actual, $puntos[$i]);
                if ($d < $menor) {
                    $menor = $d;
                    $elegido = $k;
                }
            }
            $i = $pendientes[$elegido];
            unset($pendientes[$elegido]);
            $orden[] = $i;
            $actual = $puntos[$i];
        }

        // 2. Deshacer cruces: si invertir un tramo acorta el recorrido, se invierte.
        $camino = array_merge([$origen], array_map(fn ($i) => $puntos[$i], $orden));
        $indices = array_merge([-1], $orden);
        $vueltas = 0;

        do {
            $mejoro = false;
            for ($i = 1; $i < $n; $i++) {
                for ($j = $i + 1; $j <= $n; $j++) {
                    $siguiente = $camino[$j + 1] ?? null;
                    $antes = self::km($camino[$i - 1], $camino[$i]) + ($siguiente ? self::km($camino[$j], $siguiente) : 0);
                    $despues = self::km($camino[$i - 1], $camino[$j]) + ($siguiente ? self::km($camino[$i], $siguiente) : 0);

                    if ($despues < $antes - 1e-9) {
                        array_splice($camino, $i, $j - $i + 1, array_reverse(array_slice($camino, $i, $j - $i + 1)));
                        array_splice($indices, $i, $j - $i + 1, array_reverse(array_slice($indices, $i, $j - $i + 1)));
                        $mejoro = true;
                    }
                }
            }
        } while ($mejoro && ++$vueltas < 50);

        return array_map(fn ($i) => $claves[$i], array_slice($indices, 1));
    }

    /** Distancia en línea recta entre dos puntos [lat, lng], en km. */
    public static function km(array $a, array $b): float
    {
        $dLat = deg2rad($b[0] - $a[0]);
        $dLng = deg2rad($b[1] - $a[1]);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a[0])) * cos(deg2rad($b[0])) * sin($dLng / 2) ** 2;

        return 2 * 6371.0088 * asin(min(1, sqrt($h)));
    }
}