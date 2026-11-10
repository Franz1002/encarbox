<?php

namespace App\Services;

use App\Models\Ajuste;

/**
 * Precio sugerido del domicilio según la distancia desde la oficina.
 * Los anillos y precios se editan en Domicilios > Zonas y precios.
 */
class TarifaDomicilio
{
    public const CLAVE = 'domicilio.zonas';

    public const ANILLOS_INICIALES = [
        ['hasta_km' => 3, 'precio' => 10],
        ['hasta_km' => 6, 'precio' => 15],
    ];

    public const FUERA_DE_ZONA = ['coordinar', 'sin_cobertura'];

    public const FACTOR_CALLE_INICIAL = 1.3;

    public const MAX_ANILLOS = 5;

    /**
     * Configuración vigente: anillos (de cerca a lejos), qué pasa fuera de ellos y el factor de calle.
     *
     * @return array{anillos: array<int, array{hasta_km: float, precio: float}>, fuera_de_zona: string, factor_calle: float}
     */
    public static function config(): array
    {
        $guardado = Ajuste::obtener(self::CLAVE, []);
        $guardado = is_array($guardado) ? $guardado : [];

        $anillos = self::normalizar($guardado['anillos'] ?? []);
        $fuera = $guardado['fuera_de_zona'] ?? 'coordinar';
        $factor = (float) ($guardado['factor_calle'] ?? self::FACTOR_CALLE_INICIAL);

        return [
            'anillos' => $anillos ?: self::normalizar(self::ANILLOS_INICIALES),
            'fuera_de_zona' => in_array($fuera, self::FUERA_DE_ZONA, true) ? $fuera : 'coordinar',
            'factor_calle' => ($factor >= 1 && $factor <= 2) ? $factor : self::FACTOR_CALLE_INICIAL,
        ];
    }

    public static function anillos(): array
    {
        return self::config()['anillos'];
    }

    public static function fueraDeZona(): string
    {
        return self::config()['fuera_de_zona'];
    }

    public static function factorCalle(): float
    {
        return self::config()['factor_calle'];
    }

    public static function guardar(array $anillos, string $fueraDeZona, float $factorCalle): void
    {
        Ajuste::guardar(self::CLAVE, [
            'anillos' => self::normalizar($anillos),
            'fuera_de_zona' => in_array($fueraDeZona, self::FUERA_DE_ZONA, true) ? $fueraDeZona : 'coordinar',
            'factor_calle' => round(min(2, max(1, $factorCalle)), 2),
        ]);
    }

    /** Distancia en línea recta desde la oficina, en km (la misma que dibuja el mapa). */
    public static function distanciaKm(float $lat, float $lng): float
    {
        $oficina = config('encarbox.oficina');
        $radioTierra = 6371.0088;

        $dLat = deg2rad($lat - $oficina['lat']);
        $dLng = deg2rad($lng - $oficina['lng']);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($oficina['lat'])) * cos(deg2rad($lat)) * sin($dLng / 2) ** 2;

        return 2 * $radioTierra * asin(min(1, sqrt($a)));
    }

    /**
     * Precio sugerido para un punto. El anillo sale de la distancia en línea recta,
     * igual que en el mapa; km_calle es solo una estimación del recorrido.
     *
     * @return array{km: float, km_calle: float, anillo: int|null, precio: float|null}
     */
    public static function sugerir(float $lat, float $lng): array
    {
        $config = self::config();
        $km = self::distanciaKm($lat, $lng);
        $anillo = null;
        $precio = null;

        foreach ($config['anillos'] as $i => $a) {
            if ($km <= $a['hasta_km']) {
                $anillo = $i + 1;
                $precio = $a['precio'];
                break;
            }
        }

        return [
            'km' => round($km, 2),
            'km_calle' => round($km * $config['factor_calle'], 1),
            'anillo' => $anillo,
            'precio' => $precio,
        ];
    }

    /** Deja los anillos válidos, ordenados de cerca a lejos, sin distancias repetidas. */
    private static function normalizar(array $anillos): array
    {
        return collect($anillos)
            ->filter(fn ($a) => is_array($a))
            ->map(fn (array $a) => [
                'hasta_km' => round((float) ($a['hasta_km'] ?? 0), 2),
                'precio' => round((float) ($a['precio'] ?? -1), 2),
            ])
            ->filter(fn (array $a) => $a['hasta_km'] > 0 && $a['precio'] >= 0)
            ->sortBy('hasta_km')
            ->unique('hasta_km')
            ->take(self::MAX_ANILLOS)
            ->values()
            ->all();
    }
}