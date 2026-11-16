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
    // HeiGIT, que lo mantiene, la pasó a api.heigit.org. La clave es la misma
    public const URL = 'https://api.heigit.org/openrouteservice/v2/directions/';

    /** Segundos para esperar la respuesta: quien cobra está esperando con la ventana abierta. */
    private const SEGUNDOS_ESPERA = 8;

    /** Si el punto cae lejos de una calle (dentro de un terreno), hasta dónde se busca la más cercana. */
    private const METROS_HASTA_LA_CALLE = 800;

    /** Una ruta más larga que esto no es de un domicilio en Cochabamba: es un error. */
    private const KM_MAXIMO = 200;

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

        DistanciaCalle::query()->updateOrCreate(
            ['desde' => self::desde(), 'lat' => self::coordenada($lat), 'lng' => self::coordenada($lng)],
            ['metros' => $ruta['metros'], 'segundos' => $ruta['segundos']],
        );

        return self::resultado($ruta['metros'], $ruta['segundos']);
    }

    /** @return array{metros: int, segundos: ?int}|null */
    private static function pedir(float $lat, float $lng): ?array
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
                ->post(self::URL . $perfil, [
                    // openrouteservice pide primero la longitud y después la latitud
                    'coordinates' => [[(float) $oficina['lng'], (float) $oficina['lat']], [$lng, $lat]],
                    // La oficina está sobre la calle; el cliente puede marcar dentro de su terreno
                    'radiuses' => [-1, self::METROS_HASTA_LA_CALLE],
                    'instructions' => false,
                    'geometry' => false,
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

        return [
            'metros' => (int) round($metros),
            'segundos' => isset($resumen['duration']) && is_numeric($resumen['duration']) ? (int) round((float) $resumen['duration']) : null,
        ];
    }

    /** @return array{km: float, minutos: ?int} */
    private static function resultado(int $metros, ?int $segundos): array
    {
        return [
            'km' => round($metros / 1000, 2),
            'minutos' => $segundos !== null ? (int) max(1, ceil($segundos / 60)) : null,
        ];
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
