<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Bitacora;

/**
 * Precio sugerido del domicilio según la distancia por calle desde la oficina, por tramos: hasta
 * 4 km un precio, de 4 a 8 km otro, de 8 a 12 km otro. Más lejos que el último tramo no hay precio:
 * el personal lo acuerda con el cliente, o no se hace domicilio. El almacenaje se cobra aparte.
 *
 * La distancia por calle la da RutaPorCalle (openrouteservice). Mientras no está, o si el servicio
 * no respondió, se estima con la línea recta por el factor de calle. El precio es una sugerencia:
 * quien cobra lo puede cambiar. Los tramos se editan en Domicilios > Zonas y precios.
 *
 * Los tramos los pidieron los socios el 16 de noviembre de 2026 (el precio del segundo lo corrigieron
 * el 17). Antes hubo dos formas: anillos en línea recta (hasta el 14 de noviembre) y base + precio
 * por km (desde ese día). Una tarifa guardada de esas formas no se convierte: se usan los tramos
 * iniciales hasta que la guarden de nuevo.
 */
class TarifaDomicilio
{
    public const CLAVE = 'domicilio.zonas';

    /** Los que pidieron los socios: de 0 a 4 km Bs 15, de 4 a 8 km Bs 20 y de 8 a 12 km Bs 25. */
    public const INICIAL = [
        'tramos' => [
            ['hasta_km' => 4.0, 'precio' => 15.0],
            ['hasta_km' => 8.0, 'precio' => 20.0],
            ['hasta_km' => 12.0, 'precio' => 25.0],
        ],
        'fuera_de_zona' => 'coordinar',
        'factor_calle' => 1.3,
    ];

    public const FUERA_DE_ZONA = ['coordinar', 'sin_cobertura'];

    /** Cuántos tramos puede tener la tarifa: son también los anillos que se dibujan en el mapa. */
    public const MAX_TRAMOS = 5;

    /** Hasta dónde puede llegar un tramo (km por calle) y cuánto puede costar: topes contra un error al escribir. */
    public const MAX_KM = 60.0;

    public const MAX_PRECIO = 500.0;

    /**
     * La tarifa vigente. "cobertura_km" es hasta dónde llega el último tramo.
     *
     * @return array{tramos: array<int, array{hasta_km: float, precio: float}>, cobertura_km: float, fuera_de_zona: string, factor_calle: float}
     */
    public static function config(): array
    {
        return self::normalizar(self::guardado());
    }

    /**
     * ¿Lo guardado es de antes de los tramos (anillos, o base + por km)? Entonces config() devuelve
     * los tramos iniciales, y la página de Zonas y precios lo avisa hasta que guarden.
     */
    public static function vieneDeAntes(): bool
    {
        $guardado = self::guardado();

        return ! isset($guardado['tramos']) && (isset($guardado['base']) || ! empty($guardado['anillos']));
    }

    public static function guardar(array $datos): void
    {
        $antes = self::config();
        $tarifa = self::normalizar($datos);
        // La cobertura sale de los tramos: no se guarda dos veces
        unset($tarifa['cobertura_km']);

        Ajuste::guardar(self::CLAVE, $tarifa);

        self::anotarCambio($antes, self::config());
    }

    /** A la bitácora, si algo cambió: la tarifa de antes y la de ahora, en palabras. */
    private static function anotarCambio(array $antes, array $ahora): void
    {
        $enPalabras = fn (array $c): string => collect(self::resumen($c))
            ->map(fn (array $fila): string => $fila['tramo'] . ': ' . $fila['precio'])
            ->implode(' · ');

        $lineas = [];

        if ($enPalabras($antes) !== $enPalabras($ahora)) {
            $lineas[] = Bitacora::dato('Antes', $enPalabras($antes));
            $lineas[] = Bitacora::dato('Ahora', $enPalabras($ahora));
        }

        if (self::km($antes['factor_calle']) !== self::km($ahora['factor_calle'])) {
            $lineas[] = Bitacora::cambio('Factor de calle', self::km($antes['factor_calle']), self::km($ahora['factor_calle']));
        }

        if ($lineas !== []) {
            Bitacora::anotar('ajustes', 'Cambió la tarifa del domicilio', null, $lineas);
        }
    }

    /**
     * El tramo que le toca a una distancia por calle, o null si queda más lejos que el último.
     * Un tramo incluye su final: con tramos hasta 4 y hasta 8, a 4,0 km le toca el primero.
     *
     * @return array{desde_km: float, hasta_km: float, precio: float}|null
     */
    public static function tramo(float $kmCalle, ?array $config = null): ?array
    {
        $c = $config !== null ? self::normalizar($config) : self::config();
        // Con dos decimales, como se guardan las distancias: 4,0 km no queda "más lejos" que 4 por un redondeo
        $kmCalle = round($kmCalle, 2);
        $desde = 0.0;

        foreach ($c['tramos'] as $t) {
            if ($kmCalle <= $t['hasta_km']) {
                return ['desde_km' => $desde, 'hasta_km' => $t['hasta_km'], 'precio' => $t['precio']];
            }

            $desde = $t['hasta_km'];
        }

        return null;
    }

    /**
     * Los tramos de la tarifa, ordenados por distancia.
     *
     * @return array<int, array{hasta_km: float, precio: float}>
     */
    public static function tramos(?array $config = null): array
    {
        return ($config !== null ? self::normalizar($config) : self::config())['tramos'];
    }

    /** Precio para una distancia por calle: el de su tramo. Null si queda más lejos que el último. */
    public static function precio(float $kmCalle, ?array $config = null): ?float
    {
        return self::tramo($kmCalle, $config)['precio'] ?? null;
    }

    /**
     * Precio sugerido para un punto. Con $consultar se le pide la ruta a openrouteservice si todavía no
     * está calculada (Cobrar, la vista previa de Zonas); sin él solo se usa la que ya está guardada:
     * el mapa se actualiza solo cada pocos segundos y no tiene que pedir rutas.
     *
     * @return array{km: float, km_calle: float, por_calle: bool, minutos: ?int, precio: ?float, tramo: ?array{desde_km: float, hasta_km: float, precio: float}}
     */
    public static function sugerir(float $lat, float $lng, bool $consultar = false, ?array $config = null): array
    {
        $c = $config !== null ? self::normalizar($config) : self::config();
        $km = self::distanciaKm($lat, $lng);
        $ruta = $consultar ? RutaPorCalle::calcular($lat, $lng) : RutaPorCalle::guardada($lat, $lng);
        $kmCalle = $ruta['km'] ?? round($km * $c['factor_calle'], 2);
        $tramo = self::tramo($kmCalle, $c);

        return [
            'km' => round($km, 2),
            'km_calle' => round($kmCalle, 2),
            // false: la distancia por calle es una estimación (línea recta por el factor de calle)
            'por_calle' => $ruta !== null,
            'minutos' => $ruta['minutos'] ?? null,
            'precio' => $tramo['precio'] ?? null,
            'tramo' => $tramo,
        ];
    }

    /**
     * Anillos para dibujar en el mapa, de referencia: uno por tramo. El mapa mide en línea recta, así
     * que cada anillo va donde termina su tramo dividido por el factor de calle; "km_calle" es el final
     * del tramo tal como está escrito. El precio de cada domicilio sale de su propia ruta por calle.
     *
     * @return array<int, array{hasta_km: float, precio: float, km_calle: float}>
     */
    public static function anillosReferencia(?array $config = null): array
    {
        $c = $config !== null ? self::normalizar($config) : self::config();

        return array_map(fn (array $t): array => [
            'hasta_km' => round($t['hasta_km'] / $c['factor_calle'], 2),
            'precio' => $t['precio'],
            'km_calle' => $t['hasta_km'],
        ], $c['tramos']);
    }

    /**
     * Lo que usan los mapas (Mapa de domicilios, Mi ruta, Zonas y precios): los anillos de referencia,
     * qué pasa más lejos, la cobertura en km por calle y el factor de calle para estimar recorridos.
     *
     * @return array{anillos: array<int, array{hasta_km: float, precio: float, km_calle: float}>, fuera_de_zona: string, cobertura_km: float, factor_calle: float}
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

    /**
     * Los tramos en palabras, para mostrar: "De 0 a 4 km" => "Bs 15", … y "Más de 12 km" => "a coordinar".
     *
     * @return array<int, array{tramo: string, precio: string}>
     */
    public static function resumen(?array $config = null): array
    {
        $c = $config !== null ? self::normalizar($config) : self::config();
        $filas = [];
        $desde = 0.0;

        foreach ($c['tramos'] as $t) {
            $filas[] = [
                'tramo' => 'De ' . self::km($desde) . ' a ' . self::km($t['hasta_km']) . ' km',
                'precio' => CobroDomicilio::bs($t['precio']),
            ];
            $desde = $t['hasta_km'];
        }

        $filas[] = [
            'tramo' => 'Más de ' . self::km($desde) . ' km',
            'precio' => $c['fuera_de_zona'] === 'sin_cobertura' ? 'sin cobertura' : 'a coordinar',
        ];

        return $filas;
    }

    /** Un número de kilómetros como se escribe: "4", "7,5". */
    public static function km(float $valor): string
    {
        return str_replace('.', ',', (string) round($valor, 2));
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

    private static function guardado(): array
    {
        $guardado = Ajuste::obtener(self::CLAVE, []);

        return is_array($guardado) ? $guardado : [];
    }

    /**
     * Deja la tarifa con todos sus datos y dentro de límites razonables. Los tramos quedan ordenados
     * por distancia, sin repetidos y con números válidos; si no queda ninguno, valen los iniciales.
     *
     * @return array{tramos: array<int, array{hasta_km: float, precio: float}>, cobertura_km: float, fuera_de_zona: string, factor_calle: float}
     */
    private static function normalizar(array $c): array
    {
        $tramos = collect(is_array($c['tramos'] ?? null) ? $c['tramos'] : [])
            ->filter(fn ($t): bool => is_array($t) && is_numeric($t['hasta_km'] ?? null) && is_numeric($t['precio'] ?? null))
            ->map(fn (array $t): array => [
                'hasta_km' => round((float) $t['hasta_km'], 2),
                'precio' => round((float) $t['precio'], 2),
            ])
            ->filter(fn (array $t): bool => $t['hasta_km'] > 0 && $t['hasta_km'] <= self::MAX_KM && $t['precio'] >= 0 && $t['precio'] <= self::MAX_PRECIO)
            ->sortBy('hasta_km')
            // Dos tramos que terminan en el mismo km: vale el primero
            ->unique(fn (array $t): string => number_format($t['hasta_km'], 2, '.', ''))
            ->take(self::MAX_TRAMOS)
            ->values()
            ->all();

        if ($tramos === []) {
            $tramos = self::INICIAL['tramos'];
        }

        $factor = is_numeric($c['factor_calle'] ?? null)
            ? round(min(2, max(1, (float) $c['factor_calle'])), 2)
            : self::INICIAL['factor_calle'];

        return [
            'tramos' => $tramos,
            'cobertura_km' => end($tramos)['hasta_km'],
            'fuera_de_zona' => in_array($c['fuera_de_zona'] ?? null, self::FUERA_DE_ZONA, true) ? $c['fuera_de_zona'] : 'coordinar',
            'factor_calle' => $factor,
        ];
    }
}
