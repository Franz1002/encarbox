<?php

namespace App\Services;

use App\Models\Package;
use App\Services\Avisos\AvisosCelular;
use App\Services\WhatsApp\CloudApi;
use App\Services\WhatsApp\CobroWhatsapp;
use App\Services\WhatsApp\Respuestas;
use App\Support\Domicilio;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * El domicilio «como Yango» (21 de diciembre, a pedido de Franz; eligió 1A y 2A): en la página «Marcar en el mapa»
 * (MarcarUbicacion) el cliente mueve el punto hasta su casa y ve al momento cuánto le cuesta, con la ruta dibujada;
 * si le conviene, toca «Confirmar» y le llega solo el QR por WhatsApp; si no, «Mejor lo recojo en la oficina».
 *
 * El precio es el final (1A): la tarifa por tramos de la distancia por calle (TarifaDomicilio), con la promoción
 * encendida si la hay (Promociones), más el almacenaje hasta el día de entrega (CobroDomicilio::calcular). Al cliente
 * se le dice solo el total, como siempre. Al confirmar se vuelve a calcular en el servidor: lo que mostró la página
 * no se cree. El personal ya no fija el monto de estos pedidos: solo revisa el pago, y puede cobrar de nuevo con otro
 * monto si hace falta.
 *
 * Lo que no tiene precio (más lejos que el último tramo) queda pedido como antes, para que el personal coordine.
 *
 * Servicios: la ruta la da openrouteservice (gratis hasta 2.000 rutas por día). Se pide recién cuando el cliente deja
 * de mover el punto, y la misma ruta se guarda unos minutos: así no se gastan rutas de más.
 */
final class CotizarDomicilio
{
    /** Cuánto se guarda una ruta pedida para el mismo lugar (el cliente mueve el punto de ida y vuelta). */
    private const MINUTOS_RUTA = 15;

    /**
     * Las rutas que puede pedir la página pública de precios. openrouteservice da gratis 2.000 por día y 40 por minuto
     * para todo el sistema: cuando en el día ya se usaron estas, o en el último minuto se pidieron muchas, el sitio
     * muestra un precio aproximado y las demás quedan para los clientes que están pidiendo su domicilio.
     */
    public const RUTAS_DEL_DIA_PARA_EL_SITIO = 1200;

    public const RUTAS_POR_MINUTO_DEL_SITIO = 15;

    /**
     * Cuánto cuesta llevarlo hasta ese lugar.
     *
     * @return array{zona: string, total: ?float, texto: ?string, promocion: ?string, recorrido: array<int, array{0: float, 1: float}>, por_calle: bool}
     *   zona: 'ok' (tiene precio), 'lejos' (más allá del último tramo: se coordina) o 'fuera' (fuera de la ciudad)
     */
    public static function cotizar(Package $paquete, float $lat, float $lng): array
    {
        $vacio = ['total' => null, 'texto' => null, 'promocion' => null, 'recorrido' => [], 'por_calle' => false];

        if (! Recojos::enCochabamba($lat, $lng)) {
            return ['zona' => 'fuera'] + $vacio;
        }

        [$normal, $ruta] = self::precioNormal($lat, $lng);

        if ($normal === null) {
            return ['zona' => 'lejos'] + $vacio;
        }

        [$domicilio, $promocion] = self::conPromocion((float) $normal);
        $total = CobroDomicilio::calcular($paquete, $domicilio)['total'];

        return [
            'zona' => 'ok',
            'total' => $total,
            'texto' => CobroDomicilio::bs($total),
            'promocion' => $promocion?->nombre,
            'recorrido' => (array) ($ruta['recorrido'] ?? []),
            'por_calle' => $ruta !== null,
        ];
    }

    /**
     * Cuánto costaría llevarlo hasta ese lugar, para quien todavía no tiene un paquete: la página de Tarifas (22 de
     * diciembre, a pedido de Franz, 1A y 2A). Sale de la tarifa y la promoción que haya en el panel en ese momento, más
     * el almacenaje de un paquete pequeño por un período: por eso la página dice que puede variar.
     *
     * No guarda el lugar, y lo redondea a unos 10 metros antes de pedir la ruta.
     *
     * @return array{zona: string, texto: ?string, promocion: ?string, recorrido: array<int, array{0: float, 1: float}>, por_calle: bool, coordinar: bool}
     *   zona: como en cotizar(); coordinar: más lejos que el último tramo se acuerda por WhatsApp (o no se llega)
     */
    public static function paraElSitio(float $lat, float $lng): array
    {
        $lat = round($lat, 4);
        $lng = round($lng, 4);
        $vacio = ['texto' => null, 'promocion' => null, 'recorrido' => [], 'por_calle' => false, 'coordinar' => TarifaDomicilio::config()['fuera_de_zona'] === 'coordinar'];

        if (! Recojos::enCochabamba($lat, $lng)) {
            return ['zona' => 'fuera'] + $vacio;
        }

        [$normal, $ruta] = self::precioNormal($lat, $lng, delSitio: true);
        $deLaRuta = ['recorrido' => (array) ($ruta['recorrido'] ?? []), 'por_calle' => $ruta !== null];

        if ($normal === null) {
            return ['zona' => 'lejos'] + $deLaRuta + $vacio;
        }

        [$domicilio, $promocion] = self::conPromocion((float) $normal);

        return [
            'zona' => 'ok',
            'texto' => CobroDomicilio::bs($domicilio + self::almacenajeMinimo()),
            'promocion' => $promocion?->nombre,
        ] + $deLaRuta + $vacio;
    }

    /**
     * El «desde Bs 18» del sitio, sin el «Bs»: el precio más bajo de Zonas y precios más el almacenaje de un paquete
     * pequeño. Hasta el 22 de diciembre era un número escrito en config/encarbox.php, que no cambiaba con el panel.
     */
    /**
     * El precio para el personal al enviar un paquete a domicilio a mano (23 de diciembre, a pedido de Franz): como
     * cotizar(), pero con el domicilio y el almacenaje por separado, para prellenar el monto que se puede cambiar.
     *
     * @return array{zona: string, domicilio: ?float, almacenaje: ?float, total: ?float, texto: ?string, promocion: ?string, recorrido: array, por_calle: bool}
     */
    public static function paraElPanel(Package $paquete, float $lat, float $lng): array
    {
        $vacio = ['domicilio' => null, 'almacenaje' => null, 'total' => null, 'texto' => null, 'promocion' => null, 'recorrido' => [], 'por_calle' => false];

        if (! Recojos::enCochabamba($lat, $lng)) {
            return ['zona' => 'fuera'] + $vacio;
        }

        [$normal, $ruta] = self::precioNormal($lat, $lng);

        if ($normal === null) {
            return ['zona' => 'lejos'] + $vacio;
        }

        [$domicilio, $promocion] = self::conPromocion((float) $normal);
        $cobro = CobroDomicilio::calcular($paquete, $domicilio);

        return [
            'zona' => 'ok',
            'domicilio' => $domicilio,
            'almacenaje' => $cobro['almacenaje'],
            'total' => $cobro['total'],
            'texto' => CobroDomicilio::bs($cobro['total']),
            'promocion' => $promocion?->nombre,
            'recorrido' => (array) ($ruta['recorrido'] ?? []),
            'por_calle' => $ruta !== null,
        ];
    }

    public static function desde(): string
    {
        try {
            $tramos = TarifaDomicilio::tramos();
        } catch (QueryException) {
            // Sin la base (o antes de la primera migración) el sitio abre igual, con la tarifa inicial
            $tramos = TarifaDomicilio::INICIAL['tramos'];
        }

        $menor = min(array_column($tramos, 'precio'));

        return str_replace('Bs ', '', CobroDomicilio::bs($menor + self::almacenajeMinimo()));
    }

    /** El almacenaje de un paquete pequeño por un período (el tarifario del sitio). */
    public static function almacenajeMinimo(): float
    {
        return (float) collect(config('encarbox.sitio.tarifas'))->min('bs');
    }

    /** La ruta para la página pública, si todavía quedan de las suyas (mira RUTAS_DEL_DIA_PARA_EL_SITIO). */
    private static function rutaParaElSitio(float $lat, float $lng): ?array
    {
        if (UsoMapas::hoy(UsoMapas::RUTAS) >= self::RUTAS_DEL_DIA_PARA_EL_SITIO) {
            return null;
        }

        return RateLimiter::attempt(
            'cotizar-sitio-rutas',
            self::RUTAS_POR_MINUTO_DEL_SITIO,
            // attempt() cambia un null por true: va dentro de un arreglo
            fn (): array => [RutaPorCalle::conRecorrido($lat, $lng, guardar: false)],
        )[0] ?? null;
    }

    /**
     * El precio del domicilio (sin promoción) hasta ese lugar y la ruta de donde sale. La misma ruta se guarda un rato
     * (con 4 decimales: unos 10 metros), y de ella sale el precio: así lo que el cliente vio en el mapa es justo lo que
     * se cobra al confirmar. Sin openrouteservice, la distancia estimada (la recta por el factor de calle).
     *
     * @return array{0: ?float, 1: ?array}
     */
    private static function precioNormal(float $lat, float $lng, bool $delSitio = false): array
    {
        $clave = 'cotizar.' . round($lat, 4) . ',' . round($lng, 4);
        $ruta = Cache::remember($clave, now()->addMinutes(self::MINUTOS_RUTA), fn () => $delSitio
            ? self::rutaParaElSitio($lat, $lng)
            : RutaPorCalle::conRecorrido($lat, $lng));

        $km = $ruta['km'] ?? TarifaDomicilio::sugerir($lat, $lng)['km_calle'];

        return [TarifaDomicilio::precio((float) $km), $ruta];
    }

    /**
     * «Confirmar»: guarda el lugar, cobra con el precio del sistema y le manda el QR por WhatsApp. Devuelve:
     * 'cobro_enviado', 'cobro_sin_enviar' (quedó cobrado, el personal se lo manda a mano), 'sin_costo' (no hay nada que
     * pagar: queda por entregar), 'coordinar' (más lejos que el último tramo: queda pedido para el personal) o
     * 'no_se_puede' (mientras tanto ya se le cobró, o el paquete ya no espera).
     */
    public static function confirmar(Package $paquete, float $lat, float $lng, string $referencia): string
    {
        $guardado = MarcarUbicacion::guardar($paquete, $lat, $lng, $referencia, avisar: false);

        if ($guardado === 'no_se_puede') {
            return $guardado;
        }

        $paquete->refresh();
        // El mismo cálculo que vio en el mapa (no lo que mandó la página)
        [$normal] = self::precioNormal($lat, $lng);

        // Sin precio: lo coordina el personal, como antes de esto
        if ($normal === null || ! CobroDomicilio::puedeCobrar($paquete)) {
            AvisosCelular::avisar('pedido', $paquete);

            return 'coordinar';
        }

        [$domicilio, $promocion] = self::conPromocion((float) $normal);
        $cobro = CobroDomicilio::cobrar($paquete, $domicilio, $promocion?->getKey());

        if ($cobro === null) {
            AvisosCelular::avisar('pedido', $paquete);

            return 'coordinar';
        }

        if ($cobro['total'] <= 0) {
            CobroDomicilio::confirmarPago($paquete, Domicilio::siguienteDiaHabil());

            return 'sin_costo';
        }

        // El QR con el total, como cuando cobra el personal. Si no sale, queda cobrado y el personal lo ve en el mapa
        // («Falta enviarle el cobro al cliente»)
        $envio = app(CobroWhatsapp::class)->enviar($paquete);

        if (! $envio['enviado']) {
            AvisosCelular::avisar('pedido', $paquete);

            return 'cobro_sin_enviar';
        }

        return 'cobro_enviado';
    }

    /**
     * «Mejor lo recojo en la oficina»: deja de ser a domicilio (mientras no esté cobrado) y se le dice por WhatsApp
     * dónde y cuándo retirarlo, lo mismo que con «Retiro en oficina». Devuelve false si ya no se puede.
     */
    public static function recogerEnOficina(Package $paquete): bool
    {
        $paquete->refresh();

        if ($paquete->estado !== 'pendiente' || ! MarcarUbicacion::sePuede($paquete)) {
            return false;
        }

        if ($paquete->domicilio && CobroDomicilio::puedeQuitar($paquete)) {
            CobroDomicilio::quitar($paquete, 'El cliente eligió recogerlo en la oficina, en el mapa del precio');
        } else {
            $paquete->update(['domicilio_estado' => null]);
        }

        $telefono = (string) $paquete->destinatario_telefono;

        if (config('encarbox.whatsapp_api_enabled') && CobroWhatsapp::puedeResponder($telefono)) {
            try {
                app(CloudApi::class)->enviarConEnlaces($telefono, Respuestas::oficina($paquete, ' ' . $paquete->codigo), $paquete->id);
            } catch (Throwable $e) {
                Log::warning('WhatsApp: no salió el «Retiro en oficina» del mapa del precio (' . $paquete->codigo . '): ' . $e->getMessage());
            }
        }

        return true;
    }

    /**
     * El precio del domicilio con la promoción encendida, si la hay y baja el precio.
     *
     * @return array{0: float, 1: ?\App\Models\Promocion}
     */
    private static function conPromocion(float $normal): array
    {
        $promocion = Promociones::activa();

        if ($promocion === null) {
            return [$normal, null];
        }

        $conPromocion = Promociones::precio($promocion, $normal);

        return $conPromocion < $normal ? [$conPromocion, $promocion] : [$normal, null];
    }
}
