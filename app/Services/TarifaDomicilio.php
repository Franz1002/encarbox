<?php

namespace App\Services;

use App\Models\Ajuste;

class TarifaDomicilio
{
    /** Propuesta inicial, hasta que se definan los precios en el sistema. */
    public const ANILLOS_INICIALES = [
        ['hasta_km' => 3, 'precio' => 10],
        ['hasta_km' => 6, 'precio' => 15],
    ];

    /** Anillos ordenados de menor a mayor distancia. */
    public static function anillos(): array
    {
        $anillos = collect(Ajuste::obtener('domicilio.tarifas', self::ANILLOS_INICIALES))
            ->filter(fn ($a) => isset($a['hasta_km'], $a['precio']) && $a['hasta_km'] > 0)
            ->map(fn ($a) => ['hasta_km' => (float) $a['hasta_km'], 'precio' => (float) $a['precio']])
            ->sortBy('hasta_km')
            ->values()
            ->all();

        return $anillos ?: self::ANILLOS_INICIALES;
    }

    /** Qué pasa después del último anillo: 'coordinar' o 'sin_cobertura'. */
    public static function fueraDeZona(): string
    {
        return Ajuste::obtener('domicilio.fuera_de_zona') === 'sin_cobertura' ? 'sin_cobertura' : 'coordinar';
    }

    /** Cuánto más largo es el recorrido por calle que la línea recta. */
    public static function factorCalle(): float
    {
        return (float) Ajuste::obtener('domicilio.factor_calle', 1.3);
    }

    /** Distancia en línea recta desde la oficina, en kilómetros. */
    public static function distanciaKm(float $lat, float $lng): float
    {
        $o = config('encarbox.oficina');
        $dLat = deg2rad($lat - $o['lat']);
        $dLng = deg2rad($lng - $o['lng']);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($o['lat'])) * cos(deg2rad($lat)) * sin($dLng / 2) ** 2;

        return 2 * 6371.0088 * asin(min(1, sqrt($a)));
    }

    /**
     * Precio sugerido para una ubicación: km en línea recta, km aproximados por calle,
     * número de anillo y precio. Anillo y precio son null si queda fuera de los anillos.
     */
    public static function sugerir(float $lat, float $lng): array
    {
        $km = self::distanciaKm($lat, $lng);
        $base = ['km' => round($km, 2), 'km_calle' => round($km * self::factorCalle(), 1)];

        foreach (self::anillos() as $i => $anillo) {
            if ($km <= $anillo['hasta_km']) {
                return $base + ['anillo' => $i + 1, 'precio' => $anillo['precio']];
            }
        }

        return $base + ['anillo' => null, 'precio' => null];
    }
}