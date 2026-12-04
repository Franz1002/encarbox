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

    /** La referencia que escribió la última vez, para traerla escrita. */
    public static function referencia(Package $paquete): string
    {
        $ultima = '';

        foreach (preg_split('/\R/', (string) $paquete->domicilio_direccion) as $linea) {
            if (str_starts_with($linea, 'Referencia del cliente: ')) {
                $ultima = mb_substr($linea, mb_strlen('Referencia del cliente: '));
            }
        }

        return $ultima;
    }

    /**
     * Guarda el lugar y la referencia. Devuelve 'pedido' (quedó pedido el domicilio), 'corregido' o 'no_se_puede'
     * (mientras tanto le enviaron el cobro, o ya no espera en la oficina). Revisa y cambia en una sola transacción.
     */
    public static function guardar(Package $paquete, float $lat, float $lng, string $referencia): string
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
        if ($resultado === 'pedido') {
            AvisosCelular::avisar('pedido', $paquete);
        }

        self::responder($paquete, $resultado);

        return $resultado;
    }

    /**
     * Se lo confirma por WhatsApp, como si lo hubiera mandado por ahí: solo si escribió en las últimas 24 horas
     * (gratis) y no pidió la baja. Si no sale, la página ya se lo dijo.
     */
    private static function responder(Package $paquete, string $resultado): void
    {
        $telefono = (string) $paquete->destinatario_telefono;

        if (! config('encarbox.whatsapp_api_enabled') || ! CobroWhatsapp::puedeResponder($telefono)
            || WhatsappBaja::estaDeBaja($telefono)) {
            return;
        }

        try {
            app(CloudApi::class)->enviarConEnlaces(
                $telefono,
                $resultado === 'pedido' ? Respuestas::pedidoRegistrado() : Respuestas::ubicacionCorregida($paquete->codigo),
                $paquete->id,
            );
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no salió la confirmación de la ubicación marcada en el mapa (' . $paquete->codigo . '): ' . $e->getMessage());
        }
    }
}
