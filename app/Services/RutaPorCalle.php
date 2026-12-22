<?php

namespace App\Services;

use App\Models\DistanciaCalle;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * La distancia por calle desde la oficina hasta un punto, como la mide una app de viajes (Yango):
 * el recorrido por las calles y no la línea recta. La calcula openrouteservice, un servicio gratuito
 * con los datos de OpenStreetMap (los mismos de nuestro mapa), y se guarda en la tabla
 * distancias_calle para no pedir dos veces la misma.
 *
 * Necesita la clave ORS_API_KEY en el .env. Sin clave, o si el servicio no responde bien, devuelve
 * null y quien pregunta usa la estimación de siempre (la línea recta por el factor de calle): nunca
 * frena un cobro. Los problemas quedan en el registro con "Rutas:".
 */
class RutaPorCalle
{
    // La dirección de siempre (api.openrouteservice.org) dejó de funcionar en noviembre de 2026:
    // HeiGIT, que lo mantiene, la pasó a api.heigit.org. La clave es la misma. Si vuelve a cambiar,
    // se puede poner la nueva en ORS_URL sin tocar el código
    public const URL = 'https://api.heigit.org/openrouteservice/v2/directions/';

    /** Segundos para esperar la respuesta: quien cobra está esperando con la ventana abierta. */
    private const SEGUNDOS_ESPERA = 8;

    /** Si el punto cae lejos de una calle (dentro de un terreno), hasta dónde se busca la más cercana. */
    private const METROS_HASTA_LA_CALLE = 800;

    /** Una ruta más larga que esto no es de un domicilio en Cochabamba: es un error. */
    private const KM_MAXIMO = 200;

    /** Un recorrido codificado más largo que esto no es de una ruta en la ciudad: no se intenta leer. */
    private const MAX_LARGO_RECORRIDO = 60000;

    /** ¿Hay clave para pedir rutas? */
    public static function activa(): bool
    {
        return filled(config('services.openrouteservice.key'));
    }

    /**
     * La ruta hasta ese punto si ya se calculó antes, sin pedir nada afuera.
     *
     * @return array{km: float, minutos: ?int}|null
     */
    public static function guardada(float $lat, float $lng): ?array
    {
        $fila = DistanciaCalle::query()
            ->where('desde', self::desde())
            ->where('lat', self::coordenada($lat))
            ->where('lng', self::coordenada($lng))
            ->first();

        return $fila ? self::resultado($fila->metros, $fila->segundos) : null;
    }

    /**
     * Las rutas ya guardadas de varios puntos a la vez, sin pedir nada afuera (el reporte de domicilios, que mira
     * cientos de entregas): por clave(), "lat,lng" con 5 decimales. Los que no tienen ruta guardada no vienen.
     *
     * @param  array<int, array{0: float, 1: float}>  $puntos  [lat, lng]
     * @return array<string, array{km: float, minutos: ?int}>
     */
    public static function guardadas(array $puntos): array
    {
        if ($puntos === []) {
            return [];
        }

        // Una consulta: las latitudes y las longitudes buscadas, y después se queda con los pares pedidos
        $filas = DistanciaCalle::query()
            ->where('desde', self::desde())
            ->whereIn('lat', array_values(array_unique(array_map(fn (array $p): string => self::coordenada((float) $p[0]), $puntos))))
            ->whereIn('lng', array_values(array_unique(array_map(fn (array $p): string => self::coordenada((float) $p[1]), $puntos))))
            ->get();

        $rutas = [];

        foreach ($filas as $fila) {
            $rutas[self::clave((float) $fila->lat, (float) $fila->lng)] = self::resultado($fila->metros, $fila->segundos);
        }

        return $rutas;
    }

    /** Cómo se busca un punto en guardadas(): "lat,lng" con 5 decimales, como se guarda. */
    public static function clave(float $lat, float $lng): string
    {
        return self::coordenada($lat) . ',' . self::coordenada($lng);
    }

    /**
     * La ruta hasta ese punto: la guardada o, si no hay, la que calcula openrouteservice, que se guarda.
     * Null si no hay clave o el servicio no respondió bien.
     *
     * @return array{km: float, minutos: ?int}|null
     */
    public static function calcular(float $lat, float $lng): ?array
    {
        if ($guardada = self::guardada($lat, $lng)) {
            return $guardada;
        }

        return self::activa() ? self::pedirYGuardar($lat, $lng) : null;
    }

    /**
     * Le pide la ruta a openrouteservice aunque ya esté guardada (para probar la clave) y la guarda.
     *
     * @return array{km: float, minutos: ?int}|null
     */
    public static function pedirYGuardar(float $lat, float $lng): ?array
    {
        $ruta = self::pedir($lat, $lng);

        if ($ruta === null) {
            return null;
        }

        self::guardar($lat, $lng, $ruta);

        return self::resultado($ruta['metros'], $ruta['segundos']);
    }

    /**
     * La ruta con su recorrido por las calles, para dibujarlo en el mapa (la vista previa de Zonas y
     * precios). El recorrido no se guarda, así que se pide siempre a openrouteservice, aunque la distancia
     * ya esté guardada; la distancia y el tiempo sí se guardan, como en calcular(). Si el recorrido no se
     * pudo leer, "recorrido" viene vacío: la distancia sirve igual. Null si no hay clave o el servicio no
     * respondió bien. Con $guardar en false no queda anotado el lugar: es el de alguien que solo mira precios en el
     * sitio (CotizarDomicilio::paraElSitio).
     *
     * @return array{km: float, minutos: ?int, recorrido: array<int, array{0: float, 1: float}>}|null
     */
    public static function conRecorrido(float $lat, float $lng, bool $guardar = true): ?array
    {
        if (! self::activa()) {
            return null;
        }

        $ruta = self::pedir($lat, $lng, true);

        if ($ruta === null) {
            return null;
        }

        if ($guardar) {
            self::guardar($lat, $lng, $ruta);
        }

        return self::resultado($ruta['metros'], $ruta['segundos']) + ['recorrido' => $ruta['recorrido']];
    }

    /** @param array{metros: int, segundos: ?int} $ruta */
    private static function guardar(float $lat, float $lng, array $ruta): void
    {
        DistanciaCalle::query()->updateOrCreate(
            ['desde' => self::desde(), 'lat' => self::coordenada($lat), 'lng' => self::coordenada($lng)],
            ['metros' => $ruta['metros'], 'segundos' => $ruta['segundos']],
        );
    }

    /**
     * Con $recorrido, openrouteservice manda también el dibujo de la ruta. Sin él no lo manda: la respuesta
     * es más corta, y para el precio basta la distancia.
     *
     * @return array{metros: int, segundos: ?int, recorrido: array<int, array{0: float, 1: float}>}|null
     */
    private static function pedir(float $lat, float $lng, bool $recorrido = false): ?array
    {
        $oficina = config('encarbox.oficina');
        $perfil = (string) config('services.openrouteservice.perfil', 'driving-car');

        // Cada consulta cuenta contra las 2.000 gratis del día: se anota para el panel "Uso de mapas"
        UsoMapas::sumar(UsoMapas::RUTAS);

        try {
            $respuesta = Http::withHeaders(['Authorization' => (string) config('services.openrouteservice.key')])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(self::SEGUNDOS_ESPERA)
                ->post(self::direccion() . $perfil, [
                    // openrouteservice pide primero la longitud y después la latitud
                    'coordinates' => [[(float) $oficina['lng'], (float) $oficina['lat']], [$lng, $lat]],
                    // La oficina está sobre la calle; el cliente puede marcar dentro de su terreno
                    'radiuses' => [-1, self::METROS_HASTA_LA_CALLE],
                    'instructions' => false,
                    'geometry' => $recorrido,
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Rutas: openrouteservice no respondió (' . Str::limit(preg_replace('/\s+/', ' ', $e->getMessage()), 140) . ')');

            return null;
        }

        if (! $respuesta->successful()) {
            // El servicio dice por qué: clave equivocada, límite del día, un punto sin calle cerca… (la clave no se anota)
            $motivo = $respuesta->json('error.message') ?? $respuesta->json('error');
            Log::warning('Rutas: openrouteservice respondió ' . $respuesta->status()
                . (is_string($motivo) && $motivo !== '' ? ': ' . Str::limit($motivo, 160) : ''));

            return null;
        }

        $resumen = $respuesta->json('routes.0.summary');
        $metros = is_array($resumen) ? (float) ($resumen['distance'] ?? 0) : -1;

        if ($metros < 0 || $metros > self::KM_MAXIMO * 1000) {
            Log::warning('Rutas: la respuesta de openrouteservice no trae una ruta que sirva');

            return null;
        }

        $puntos = $recorrido ? self::decodificar($respuesta->json('routes.0.geometry')) : [];

        if ($recorrido && $puntos === []) {
            Log::warning('Rutas: la respuesta de openrouteservice no trae un recorrido que se pueda leer');
        }

        return [
            'metros' => (int) round($metros),
            'segundos' => isset($resumen['duration']) && is_numeric($resumen['duration']) ? (int) round((float) $resumen['duration']) : null,
            'recorrido' => $puntos,
        ];
    }

    /**
     * El recorrido llega como "polilínea codificada", el formato de Google: un texto con los puntos, cada
     * uno como la diferencia con el anterior, primero la latitud y después la longitud, con 5 decimales.
     * Lo pasamos a una lista de [latitud, longitud]. Si el texto no se puede leer (cortado, con letras que
     * no son del formato o con puntos imposibles) devuelve una lista vacía: el precio no depende del dibujo.
     * Ojo: con "elevation" cada punto trae un tercer número y esto ya no sirve; no se le pide.
     *
     * @return array<int, array{0: float, 1: float}>
     */
    private static function decodificar(mixed $codigo): array
    {
        if (! is_string($codigo) || $codigo === '' || strlen($codigo) > self::MAX_LARGO_RECORRIDO) {
            return [];
        }

        $largo = strlen($codigo);
        $i = 0;
        $lat = 0;
        $lng = 0;
        $puntos = [];

        while ($i < $largo) {
            $diferencias = [];

            // Cada número va en trozos de 5 bits; el bit 0x20 dice que sigue otro trozo
            for ($eje = 0; $eje < 2; $eje++) {
                $valor = 0;
                $corrimiento = 0;

                do {
                    if ($i >= $largo || $corrimiento > 30) {
                        return [];
                    }

                    $trozo = ord($codigo[$i++]) - 63;

                    if ($trozo < 0 || $trozo > 63) {
                        return [];
                    }

                    $valor |= ($trozo & 0x1f) << $corrimiento;
                    $corrimiento += 5;
                } while ($trozo >= 0x20);

                // El último bit es el signo
                $diferencias[] = ($valor & 1) ? ~($valor >> 1) : ($valor >> 1);
            }

            $lat += $diferencias[0];
            $lng += $diferencias[1];
            $punto = [round($lat / 1e5, 5), round($lng / 1e5, 5)];

            if (abs($punto[0]) > 90 || abs($punto[1]) > 180) {
                return [];
            }

            $puntos[] = $punto;
        }

        return count($puntos) >= 2 ? $puntos : [];
    }

    /** @return array{km: float, minutos: ?int} */
    private static function resultado(int $metros, ?int $segundos): array
    {
        return [
            'km' => round($metros / 1000, 2),
            'minutos' => $segundos !== null ? (int) max(1, ceil($segundos / 60)) : null,
        ];
    }

    /** La dirección del servicio, terminada en "/": la de ORS_URL si está puesta, si no la de siempre. */
    private static function direccion(): string
    {
        $url = config('services.openrouteservice.url');

        return rtrim(is_string($url) && $url !== '' ? $url : self::URL, '/') . '/';
    }

    /** Desde dónde se mide: la oficina. Si cambia de lugar, las rutas guardadas dejan de valer. */
    private static function desde(): string
    {
        $oficina = config('encarbox.oficina');

        return self::coordenada((float) $oficina['lat']) . ',' . self::coordenada((float) $oficina['lng']);
    }

    /** Una coordenada con 5 decimales (un metro), como texto: así se guarda y así se busca. */
    private static function coordenada(float $valor): string
    {
        return number_format($valor, 5, '.', '');
    }
}
