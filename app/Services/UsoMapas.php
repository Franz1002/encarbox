<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Bitacora;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * El uso de los servicios de mapas que tienen un cupo gratis, contado por el propio sistema:
 * - mapbox: las cargas del mapa detallado. Mapbox regala 50.000 al mes y cobra las que pasan.
 *   Una carga es cada vez que el mapa de Mapbox se crea en una pantalla; moverlo, acercarlo o cambiar
 *   entre sus estilos (calles, oscuro) no suma. Se cuenta al crearlo, como hace Mapbox,
 *   aunque después no llegue a dibujarse: mejor contar de más que de menos.
 * - rutas: las consultas de distancia por calle a openrouteservice, 2.000 gratis al día.
 *
 * La cuenta oficial es la de cada servicio; esta es para verla todos los días en el panel
 * ("Uso de mapas") y para cortar sola: al llegar a CORTE_MAPBOX cargas en el mes, el sistema
 * vuelve al mapa propio hasta el mes siguiente. Así nunca llega una factura.
 */
class UsoMapas
{
    public const MAPBOX = 'mapbox';

    public const RUTAS = 'rutas';

    /** Lo que Mapbox regala por mes (mapbox.com/pricing, noviembre de 2026). */
    public const MAPBOX_GRATIS = 50000;

    /** Con estas cargas en el mes el sistema deja de usar Mapbox: queda un margen por si la cuenta de Mapbox va adelantada. */
    public const CORTE_MAPBOX = 45000;

    /** Lo que openrouteservice regala por día. */
    public const RUTAS_POR_DIA = 2000;

    private const CLAVE_ENCENDIDO = 'mapbox.encendido';

    private const CLAVE_GIRO = 'mapa.giro';

    /** Anota un uso de hoy. Nunca frena lo que se estaba haciendo: si falla, queda en el registro. */
    public static function sumar(string $servicio, int $cuanto = 1): void
    {
        try {
            $hoy = now()->toDateString();

            $filas = DB::table('uso_servicios')
                ->where('fecha', $hoy)
                ->where('servicio', $servicio)
                ->increment('cantidad', $cuanto);

            if ($filas === 0) {
                // La primera del día. Si otro pedido la creó en el mismo instante, se suma a esa
                DB::table('uso_servicios')->insertOrIgnore(['fecha' => $hoy, 'servicio' => $servicio, 'cantidad' => 0]);
                DB::table('uso_servicios')->where('fecha', $hoy)->where('servicio', $servicio)->increment('cantidad', $cuanto);
            }
        } catch (Throwable $e) {
            Log::warning('Uso de mapas: no se pudo anotar (' . $servicio . ')');
        }
    }

    public static function hoy(string $servicio): int
    {
        return (int) DB::table('uso_servicios')
            ->where('fecha', now()->toDateString())
            ->where('servicio', $servicio)
            ->value('cantidad');
    }

    public static function delMes(string $servicio, ?Carbon $mes = null): int
    {
        $mes ??= now();

        return (int) DB::table('uso_servicios')
            ->where('servicio', $servicio)
            ->whereBetween('fecha', [$mes->copy()->startOfMonth()->toDateString(), $mes->copy()->endOfMonth()->toDateString()])
            ->sum('cantidad');
    }

    /**
     * El uso de cada día del mes, también los días en cero.
     *
     * @return array<int, int> día => cantidad
     */
    public static function porDia(string $servicio, ?Carbon $mes = null): array
    {
        $mes ??= now();
        $dias = array_fill(1, $mes->daysInMonth, 0);

        DB::table('uso_servicios')
            ->where('servicio', $servicio)
            ->whereBetween('fecha', [$mes->copy()->startOfMonth()->toDateString(), $mes->copy()->endOfMonth()->toDateString()])
            ->get(['fecha', 'cantidad'])
            ->each(function ($fila) use (&$dias): void {
                $dias[(int) Carbon::parse($fila->fecha)->day] = (int) $fila->cantidad;
            });

        return $dias;
    }

    /** ¿Hay clave de Mapbox en este sistema? (El valor no se muestra nunca.) */
    public static function hayClave(): bool
    {
        return filled(config('services.mapbox.token'));
    }

    /** El interruptor del panel: los socios pueden apagar Mapbox cuando quieran. */
    public static function encendido(): bool
    {
        return (bool) Ajuste::obtener(self::CLAVE_ENCENDIDO, true);
    }

    public static function encender(bool $si): void
    {
        $antes = self::encendido();
        Ajuste::guardar(self::CLAVE_ENCENDIDO, $si);

        if ($antes !== $si) {
            Bitacora::anotar('ajustes', ($si ? 'Encendió' : 'Apagó') . ' el mapa de Mapbox');
        }
    }

    /**
     * ¿Se puede girar el mapa? Lo hace un complemento (public/vendor/leaflet-rotate) que cambia por dentro cómo
     * dibuja Leaflet: por eso tiene su interruptor en el panel. Apagado, las pantallas con mapa ni lo cargan
     * y quedan con el norte arriba, como antes.
     */
    public static function giroActivo(): bool
    {
        return (bool) Ajuste::obtener(self::CLAVE_GIRO, true);
    }

    public static function girar(bool $si): void
    {
        $antes = self::giroActivo();
        Ajuste::guardar(self::CLAVE_GIRO, $si);

        if ($antes !== $si) {
            Bitacora::anotar('ajustes', ($si ? 'Encendió' : 'Apagó') . ' el giro del mapa');
        }
    }

    /** ¿Se llegó al corte de este mes? */
    public static function cortado(): bool
    {
        return self::delMes(self::MAPBOX) >= self::CORTE_MAPBOX;
    }

    /** ¿El mapa detallado se usa ahora? Hace falta la clave, el interruptor y no haber llegado al corte. */
    public static function mapboxActivo(): bool
    {
        return self::hayClave() && self::encendido() && ! self::cortado();
    }

    /**
     * Lo que necesita la página para dibujar el mapa de Mapbox, o null si no se usa.
     * La clave de Mapbox es pública por diseño (viaja al navegador). La cuenta se creó sin tarjeta:
     * su token no se puede restringir por dirección, pero tampoco puede generar una factura.
     *
     * "estilos" son los tipos de mapa que se pueden elegir (calles, oscuro): nombre => estilo de Mapbox.
     * Uno sin estilo en la configuración (el satélite, desde el 16 de noviembre de 2026) no se ofrece.
     *
     * @return array{token: string, estilos: array<string, string>, contar: string}|null
     */
    public static function paraLaPagina(): ?array
    {
        if (! self::mapboxActivo()) {
            return null;
        }

        return [
            'token' => (string) config('services.mapbox.token'),
            'estilos' => array_filter((array) config('services.mapbox.estilos')),
            'contar' => route('filament.admin.mapa.carga'),
        ];
    }

    /**
     * Lo mismo para una página de un cliente, sin sesión («Marcar en el mapa»): solo las calles, que se leen mejor
     * (el cliente no elige tipos de mapa ni sigue al tema del panel), y sin «contar»: la carga la cuenta el servidor
     * al dibujar la página. Si Mapbox falla, la página sigue con el mapa propio, como en el panel.
     *
     * @return array{token: string, estilos: array<string, string>, contar: null}|null
     */
    public static function paraElCliente(): ?array
    {
        $calles = config('services.mapbox.estilos.calles');

        if (! self::mapboxActivo() || blank($calles)) {
            return null;
        }

        return [
            'token' => (string) config('services.mapbox.token'),
            'estilos' => ['calles' => (string) $calles],
            'contar' => null,
        ];
    }
}
