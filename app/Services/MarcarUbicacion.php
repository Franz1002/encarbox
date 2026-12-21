<?php

namespace App\Services;

use App\Jobs\CalcularRutaCalle;
use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Services\Avisos\AvisosCelular;
use App\Services\WhatsApp\CloudApi;
use App\Services\WhatsApp\CobroWhatsapp;
use App\Services\WhatsApp\Respuestas;
use App\Support\Domicilio;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Marcar en el mapa dónde quiere recibir su paquete (4 de diciembre, a pedido de Franz: muchos clientes no
 * lograban mandar su ubicación por WhatsApp). Al pedirle la ubicación, además del botón de WhatsApp le llega
 * «Marcar en el mapa»: abre una página (UbicacionController) con el mapa, su GPS y un pin que se mueve con el
 * dedo; escribe su referencia y confirma. Sirve igual que mandar la ubicación y la referencia por WhatsApp.
 *
 * La puede corregir mientras el personal no le haya enviado el cobro: el precio sale de la distancia, y un cobro
 * ya enviado no se cambia solo. Después, la página le pide escribirnos por WhatsApp.
 *
 * El enlace va firmado (nadie arma el de otro paquete probando números) y vale DIAS_ENLACE días.
 */
class MarcarUbicacion
{
    public const DIAS_ENLACE = 7;

    /** Los estados en que la ubicación todavía se puede marcar o corregir. */
    public const SE_PUEDE = ['esperando_ubicacion', 'esperando_referencia', 'solicitado'];

    public const LARGO_REFERENCIA = 300;

    /** El enlace firmado de la página, para el botón «Marcar en el mapa». */
    public static function enlace(Package $paquete): string
    {
        // Firmado sin el dominio (relativo): así vale igual con www. o con http, y el servidor lo revisa con
        // hasValidRelativeSignature
        return url(URL::temporarySignedRoute('ubicacion.marcar', now()->addDays(self::DIAS_ENLACE), ['codigo' => $paquete->codigo], absolute: false));
    }

    public static function sePuede(Package $paquete): bool
    {
        return $paquete->estado === 'pendiente' && in_array($paquete->domicilio_estado, self::SE_PUEDE, true);
    }

    /** ¿Ya la había marcado (y es una corrección)? */
    public static function yaPedido(Package $paquete): bool
    {
        return $paquete->domicilio_estado === 'solicitado';
    }

    /**
     * La referencia que escribió la última vez, para traerla escrita. Si todavía no escribió ninguna y es un pedido de la
     * tienda a domicilio, la dirección que escribió al comprar (9 de diciembre).
     */
    public static function referencia(Package $paquete): string
    {
        $ultima = '';

        foreach (preg_split('/\R/', (string) $paquete->domicilio_direccion) as $linea) {
            if (str_starts_with($linea, 'Referencia del cliente: ')) {
                $ultima = mb_substr($linea, mb_strlen('Referencia del cliente: '));
            }
        }

        return $ultima !== '' ? $ultima : mb_substr((string) PedidosTienda::direccion($paquete), 0, self::LARGO_REFERENCIA);
    }

    /**
     * Guarda el lugar y la referencia. Devuelve 'pedido' (quedó pedido el domicilio), 'corregido' o 'no_se_puede'
     * (mientras tanto le enviaron el cobro, o ya no espera en la oficina). Revisa y cambia en una sola transacción.
     */
    public static function guardar(Package $paquete, float $lat, float $lng, string $referencia, bool $avisar = true): string
    {
        $referencia = mb_substr(trim(preg_replace('/\s+/u', ' ', $referencia) ?? ''), 0, self::LARGO_REFERENCIA);

        $resultado = DB::transaction(function () use ($paquete, $lat, $lng, $referencia): string {
            $p = Package::query()->lockForUpdate()->find($paquete->id);

            if (! $p || ! self::sePuede($p)) {
                return 'no_se_puede';
            }

            $corrige = self::yaPedido($p);

            // Lo que el cliente dijo antes del lugar se va: queda solo lo de ahora. Lo que escribió el personal, queda
            $lineas = array_filter(
                preg_split('/\R/', (string) $p->domicilio_direccion),
                fn (string $l): bool => trim($l) !== ''
                    && ! str_starts_with($l, 'Referencia del cliente: ')
                    && ! str_starts_with($l, '(La misma dirección de su paquete')
                    && ! str_starts_with($l, '(Marcó el lugar en el mapa'),
            );
            $lineas[] = 'Referencia del cliente: ' . $referencia;
            $lineas[] = '(Marcó el lugar en el mapa a las ' . now()->format('H:i') . ')';

            $p->update([
                'domicilio'           => true,
                'domicilio_lat'       => round($lat, 7),
                'domicilio_lng'       => round($lng, 7),
                'domicilio_direccion' => implode("\n", $lineas),
                'domicilio_estado'    => 'solicitado',
                'domicilio_fecha'     => $corrige ? ($p->domicilio_fecha ?? Domicilio::siguienteDiaHabil()) : Domicilio::siguienteDiaHabil(),
            ]);

            return $corrige ? 'corregido' : 'pedido';
        });

        if ($resultado === 'no_se_puede') {
            return $resultado;
        }

        $paquete->refresh();

        // La distancia por calle, para el precio sugerido al cobrar (en la cola, como con la ubicación de WhatsApp)
        if (RutaPorCalle::activa()) {
            CalcularRutaCalle::dispatch($lat, $lng);
        }

        // A quienes cobran, como al recibir la referencia por WhatsApp. Una corrección no: sigue «Por cobrar» y el
        // mapa ya muestra el lugar nuevo
        // Con $avisar en false lo decide quien llama: el cotizador (CotizarDomicilio) avisa solo si el cobro automático
        // no salió, porque si salió no hay nada que hacer a mano
        if ($resultado === 'pedido' && $avisar) {
            AvisosCelular::avisar('pedido', $paquete);
        }

        return $resultado;
    }

    /**
     * Se lo confirma por WhatsApp, para que sepa que nos llegó: el texto con su referencia y, debajo, el pin del lugar
     * que marcó. Solo si escribió en las últimas 24 horas (gratis: lo normal, porque acaba de tocar «Quiero domicilio»)
     * y no pidió la baja. Devuelve si salió el texto, para que la página lo diga; si no salió, la página igual le
     * dice que lo guardamos.
     */
    public static function confirmar(Package $paquete, string $resultado): bool
    {
        $telefono = (string) $paquete->destinatario_telefono;

        if ($resultado === 'no_se_puede' || ! config('encarbox.whatsapp_api_enabled')
            || ! CobroWhatsapp::puedeResponder($telefono) || WhatsappBaja::estaDeBaja($telefono)) {
            return false;
        }

        $referencia = self::referencia($paquete);
        $api = app(CloudApi::class);

        try {
            $api->enviarTexto($telefono, Respuestas::lugarMarcado((string) $paquete->codigo, $referencia, $resultado === 'corregido'), $paquete->id);
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no salió la confirmación de la ubicación marcada en el mapa (' . $paquete->codigo . '): ' . $e->getMessage());

            return false;
        }

        try {
            // WhatsApp corta la dirección del pin: la referencia va entera en el texto de arriba
            $api->enviarUbicacion($telefono, (float) $paquete->domicilio_lat, (float) $paquete->domicilio_lng,
                'Lugar de entrega', mb_strimwidth($referencia, 0, 100, '…'), $paquete->id);
        } catch (Throwable $e) {
            // El texto ya le dijo que nos llegó: sin el pin, igual sabe
            Log::warning('WhatsApp: no salió el pin del lugar marcado en el mapa (' . $paquete->codigo . '): ' . $e->getMessage());
        }

        return true;
    }
}
