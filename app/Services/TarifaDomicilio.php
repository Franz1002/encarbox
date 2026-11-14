<?php

namespace App\Services;

use App\Models\Ajuste;

/**
 * Precio sugerido del domicilio según la distancia por calle desde la oficina, como cobra una app
 * de viajes (Yango): una tarifa base más un monto por kilómetro, con un mínimo. Más lejos que la
 * cobertura no hay precio: el personal lo acuerda con el cliente, o no se hace domicilio.
 *
 * La distancia por calle la da RutaPorCalle (openrouteservice). Mientras no está, o si el servicio
 * no respondió, se estima con la línea recta por el factor de calle. El precio es una sugerencia:
 * quien cobra lo puede cambiar. Los montos se editan en Domicilios > Zonas y precios.
 *
 * Hasta el 14 de noviembre de 2026 el precio salía de anillos medidos en línea recta. Una tarifa
 * guardada así se convierte sola (desdeAnillos()) hasta que la guarden con el formulario nuevo.
 */
class TarifaDomicilio
{
    public const CLAVE = 'domicilio.zonas';

    public const INICIAL = [
        'base' => 5.0,
        'por_km' => 1.3,
        'minimo' => 10.0,
        'cobertura_km' => 10.0,
        'fuera_de_zona' => 'coordinar',
        'factor_calle' => 1.3,
    ];

    public const FUERA_DE_ZONA = ['coordinar', 'sin_cobertura'];

    /** Anillos de referencia que se dibujan en el mapa, como máximo. */
    public const MAX_ANILLOS = 5;

    /**
     * La tarifa vigente.
     *
     * @return array{base: float, por_km: float, minimo: float, cobertura_km: float, fuera_de_zona: string, factor_calle: float}
     */
    public static function config(): array
    {
        $guardado = self::guardado();

        if (self::esDeAnillos($guardado)) {
            $guardado = self::desdeAnillos($guardado['anillos'], (float) ($guardado['factor_calle'] ?? self::INICIAL['factor_calle'])) + $guardado;
        }

        return self::normalizar($guardado);
    }

    /** ¿La tarifa guardada todavía es la de anillos? Entonces los montos de config() son calculados. */
    public static function vieneDeAnillos(): bool
    {
        return self::esDeAnillos(self::guardado());
    }

    public static function guardar(array $datos): void
    {
        Ajuste::guardar(self::CLAVE, self::normalizar($datos));
    }

    /**
     * Precio para una distancia por calle: base + km × precio por km, al boliviano más cercano y nunca
     * menos que el mínimo. Null si queda más lejos que la cobertura.
     */
    public static function precio(float $kmCalle, ?array $config = null): ?float
    {
        $c = $config !== null ? self::normalizar($config) : self::config();
        // Con dos decimales, como se guardan las distancias: 7,8 km no queda "más lejos" que 7,8 por un redondeo
        $kmCalle = round($kmCalle, 2);

        if ($kmCalle > $c['cobertura_km']) {
            return null;
        }

        return (float) max($c['minimo'], round($c['base'] + $c['por_km'] * $kmCalle));
    }

    /**
     * Precio sugerido para un punto. Con $consultar se le pide la ruta a openrouteservice si todavía no
     * está calculada (Cobrar, la vista previa de Zonas); sin él solo se usa la que ya está guardada:
     * el mapa se actualiza solo cada pocos segundos y no tiene que pedir rutas.
     *
     * @return array{km: float, km_calle: float, por_calle: bool, minutos: ?int, precio: ?float}
     */
    public static function sugerir(float $lat, float $lng, bool $consultar = false, ?array $config = null): array
    {
        $c = $config !== null ? self::normalizar($config) : self::config();
        $km = self::distanciaKm($lat, $lng);
        $ruta = $consultar ? RutaPorCalle::calcular($lat, $lng) : RutaPorCalle::guardada($lat, $lng);
        $kmCalle = $ruta['km'] ?? round($km * $c['factor_calle'], 2);

        return [
            'km' => round($km, 2),
            'km_calle' => round($kmCalle, 2),
            // false: la distancia por calle es una estimación (línea recta por el factor de calle)
            'por_calle' => $ruta !== null,
            'minutos' => $ruta['minutos'] ?? null,
            'precio' => self::precio($kmCalle, $c),
        ];
    }

    /**
     * Anillos para dibujar en el mapa, de referencia. El mapa mide en línea recta, así que cada anillo
     * lleva el precio aproximado a esa distancia (línea recta por el factor de calle); el último es la
     * cobertura. El precio de cada domicilio sale de su propia ruta por calle.
     *
     * @return array<int, array{hasta_km: float, precio: float}>
     */
    public static function anillosReferencia(?array $config = null): array
    {
        $c = $config !== null ? self::normalizar($config) : self::config();
        $radio = $c['cobertura_km'] / $c['factor_calle'];
        $cantidad = (int) min(self::MAX_ANILLOS, max(1, ceil($radio / 2)));
        $anillos = [];

        for ($i = 1; $i <= $cantidad; $i++) {
            $hasta = round($radio * $i / $cantidad, 2);
            $anillos[] = [
                'hasta_km' => $hasta,
                'precio' => self::precio(min($hasta * $c['factor_calle'], $c['cobertura_km']), $c) ?? 0.0,
            ];
        }

        // Dos anillos seguidos con el mismo precio (por el mínimo) se juntan en el de afuera
        return array_values(array_filter(
            $anillos,
            fn (array $a, int $i): bool => ! isset($anillos[$i + 1]) || $anillos[$i + 1]['precio'] !== $a['precio'],
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /**
     * Lo que usan los mapas (Mapa de domicilios, Mi ruta): los anillos de referencia, qué pasa más
     * lejos, la cobertura en km por calle y el factor de calle para estimar recorridos.
     *
     * @return array{anillos: array<int, array{hasta_km: float, precio: float}>, fuera_de_zona: string, cobertura_km: float, factor_calle: float}
     */
    public static function paraMapa(?array $config = null): array
    {
        $c = $config !== null ? self::normalizar($config) : self::config();

        return [
            'anillos' => self::anillosReferencia($c),
            'fuera_de_zona' => $c['fuera_de_zona'],
            'cobertura_km' => $c['cobertura_km'],
            'factor_calle' => $c['factor_calle'],
        ];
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
     * Los montos de la tarifa nueva a partir de los anillos de antes, para que el precio no cambie de
     * golpe: el mínimo es el precio del primer anillo, la cobertura llega hasta el último (por calle) y
     * la base y el precio por km son la recta que pasa por el primero y el último.
     *
     * @return array{base?: float, por_km?: float, minimo?: float, cobertura_km?: float}
     */
    public static function desdeAnillos(array $anillos, float $factorCalle): array
    {
        $factor = $factorCalle >= 1 && $factorCalle <= 2 ? $factorCalle : self::INICIAL['factor_calle'];
        $lista = collect($anillos)
            ->filter(fn ($a) => is_array($a))
            ->map(fn (array $a) => ['km' => (float) ($a['hasta_km'] ?? 0) * $factor, 'bs' => (float) ($a['precio'] ?? -1)])
            ->filter(fn (array $a) => $a['km'] > 0 && $a['bs'] >= 0)
            ->sortBy('km')
            ->values();

        if ($lista->isEmpty()) {
            return [];
        }

        $primero = $lista->first();
        $ultimo = $lista->last();
        $porKm = $ultimo['km'] > $primero['km']
            ? max(0, ($ultimo['bs'] - $primero['bs']) / ($ultimo['km'] - $primero['km']))
            : self::INICIAL['por_km'];

        return [
            'base' => round(max(0, $primero['bs'] - $porKm * $primero['km']), 2),
            'por_km' => round($porKm, 2),
            'minimo' => round($primero['bs'], 2),
            'cobertura_km' => round($ultimo['km'], 1),
        ];
    }

    private static function guardado(): array
    {
        $guardado = Ajuste::obtener(self::CLAVE, []);

        return is_array($guardado) ? $guardado : [];
    }

    private static function esDeAnillos(array $guardado): bool
    {
        return ! isset($guardado['base']) && ! empty($guardado['anillos']) && is_array($guardado['anillos']);
    }

    /**
     * Deja la tarifa con todos sus datos y dentro de límites razonables; lo que falte o no sea un número
     * toma el valor inicial.
     *
     * @return array{base: float, por_km: float, minimo: float, cobertura_km: float, fuera_de_zona: string, factor_calle: float}
     */
    private static function normalizar(array $c): array
    {
        $numero = fn (string $clave, float $min, float $max): float => is_numeric($c[$clave] ?? null)
            ? round(min($max, max($min, (float) $c[$clave])), 2)
            : (float) self::INICIAL[$clave];

        return [
            'base' => $numero('base', 0, 500),
            'por_km' => $numero('por_km', 0, 100),
            'minimo' => $numero('minimo', 0, 500),
            'cobertura_km' => $numero('cobertura_km', 0.5, 60),
            'fuera_de_zona' => in_array($c['fuera_de_zona'] ?? null, self::FUERA_DE_ZONA, true) ? $c['fuera_de_zona'] : 'coordinar',
            'factor_calle' => $numero('factor_calle', 1, 2),
        ];
    }
}
