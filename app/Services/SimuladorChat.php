<?php

namespace App\Services;

use App\Models\Package;
use App\Services\WhatsApp\PlantillasNuevas;
use App\Services\WhatsApp\Respuestas;
use App\Support\Domicilio;
use App\Support\EnlacesWhatsapp;

/**
 * El simulador del chat de WhatsApp (1 de diciembre, a pedido de Franz): para grabar videos de cómo se pide un
 * domicilio o se elige recogerlo en la oficina, varias tomas, sin registrar un paquete de verdad (en el hosting todo es
 * de verdad) ni pagarle un aviso a Meta. Es una página que en el celular se ve como el chat de Encarbox en WhatsApp: el
 * aviso con sus botones y, al tocar como cliente, cada respuesta del sistema.
 *
 * Los textos son los de verdad, de donde los saca el sistema (la plantilla del aviso, Respuestas y CobroDomicilio), con
 * un paquete de ejemplo que no se guarda: el cliente es Alejandro Vargas, y el remitente y el número, los del ejemplo de
 * la plantilla (Tienda Sol, ENB-K3A7UV). El precio del domicilio es el del primer tramo, con la promoción encendida si
 * hay una, más el almacenaje, como lo cobra el sistema. Nada de esto se guarda ni sale del celular: la página solo muestra.
 */
final class SimuladorChat
{
    /** Cuánto tarda cada respuesta del sistema. */
    public const SEGUNDOS_RESPUESTA = 1.4;

    /** Cuánto tarda lo que en verdad manda el personal: el cobro y el pago confirmado. */
    public const SEGUNDOS_PERSONAL = 4;

    /**
     * El cliente de ejemplo. Un varón, a pedido de Franz (1 de diciembre): el del ejemplo de la plantilla de Meta, María
     * Fernández, sigue en PlantillasNuevas, que es lo que se le mandó a Meta.
     */
    public const DESTINATARIO = 'Alejandro Vargas';

    /** El paquete de ejemplo, sin guardar: las funciones de los textos lo leen como a uno de verdad. */
    public static function paquete(): Package
    {
        $almacenaje = (float) config('encarbox.costo_por_defecto', 3);

        return (new Package())->forceFill([
            'codigo' => PlantillasNuevas::EJEMPLOS['numero_paquete'],
            'destinatario_nombre' => self::DESTINATARIO,
            'remitente_nombre' => PlantillasNuevas::EJEMPLOS['nombre_remitente'],
            'costo_almacenaje' => $almacenaje,
            'domicilio_monto' => self::precios()['precio'],
            'domicilio_almacenaje' => $almacenaje,
            // Como al confirmar un pago: el siguiente día hábil
            'domicilio_fecha' => Domicilio::siguienteDiaHabil(),
        ]);
    }

    /**
     * El domicilio del primer tramo: el de siempre y, con una promoción encendida, el de la promoción (como lo sugiere
     * «Cobrar» en el Mapa de domicilios). La promoción se nombra solo si de verdad baja el precio.
     *
     * @return array{normal: float, precio: float, promocion: ?string}
     */
    public static function precios(): array
    {
        $normal = (float) (TarifaDomicilio::tramos()[0]['precio'] ?? 15);
        $promocion = Promociones::activa();
        $precio = $promocion !== null ? Promociones::precio($promocion, $normal) : $normal;

        return ['normal' => $normal, 'precio' => $precio, 'promocion' => $precio < $normal ? (string) $promocion?->nombre : null];
    }

    /** La imagen del ticket del aviso, dentro de la página (no se guarda en ningún lado). Null si GD fallara. */
    private static function imagenDelAviso(Package $paquete): ?string
    {
        try {
            return 'data:image/png;base64,' . base64_encode(TicketImagen::png($paquete));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Todo lo que muestra el chat, en el orden en que llega.
     *
     * @return array<string, mixed>
     */
    public static function guion(): array
    {
        $paquete = self::paquete();
        $codigo = (string) $paquete->codigo;
        $total = CobroDomicilio::total($paquete);
        $precios = self::precios();

        // La plantilla del aviso, con lo que le pone el sistema a cada variable (AvisosWhatsapp)
        $variables = [
            'nombre_destinatario' => (string) $paquete->destinatario_nombre,
            'nombre_remitente' => (string) $paquete->remitente_nombre,
            'numero_paquete' => $codigo,
            'almacenaje' => PlantillasNuevas::almacenaje($paquete),
            'horario' => PaquetesSinRecoger::horario(),
        ];
        $aviso = (string) preg_replace_callback(
            '/\{\{(\w+)\}\}/',
            fn (array $v): string => $variables[$v[1]] ?? $v[0],
            PlantillasNuevas::CUERPO_IMAGEN,
        );

        return [
            // El aviso con el ticket como imagen (la plantilla aviso_paquete_imagen_v3, desde el 5 de diciembre también
            // aquí): la misma imagen que arma el sistema (TicketImagen), con el paquete de ejemplo
            'aviso' => [
                'imagen' => self::imagenDelAviso($paquete),
                'texto' => $aviso,
                'pie' => PlantillasNuevas::PIE,
                'botones' => PlantillasNuevas::BOTONES,
            ],
            'pedirUbicacion' => Respuestas::pedirUbicacion(' ' . $codigo),
            'ubicacionRecibida' => Respuestas::ubicacionRecibida(),
            'pedidoRegistrado' => Respuestas::pedidoRegistrado(),
            'cobro' => CobroDomicilio::mensaje($paquete, conElQr: true),
            'comprobanteRecibido' => Respuestas::comprobanteRecibido($codigo),
            // Como sale por WhatsApp desde el 4 de diciembre: el seguimiento en un botón y la oficina como pin
            'pagoConfirmado' => EnlacesWhatsapp::partir(CobroDomicilio::mensajePagoConfirmado($paquete)),
            'oficina' => EnlacesWhatsapp::partir(Respuestas::oficina($paquete, ' ' . $codigo)),
            'direccion' => config('encarbox.sitio.direccion') . ', Cochabamba',
            'codigo' => $codigo,
            'destinatario' => (string) $paquete->destinatario_nombre,
            'remitente' => (string) $paquete->remitente_nombre,
            // Para que quien graba vea, antes de empezar, el precio que va a salir (en el menú del simulador)
            'precio' => [
                'domicilio' => CobroDomicilio::bs($precios['precio']),
                'normal' => CobroDomicilio::bs($precios['normal']),
                'almacenaje' => CobroDomicilio::bs((float) $paquete->domicilio_almacenaje),
                'total' => CobroDomicilio::bs($total),
                'promocion' => $precios['promocion'],
            ],
            'total' => $total,
            'esperas' => ['respuesta' => self::SEGUNDOS_RESPUESTA, 'personal' => self::SEGUNDOS_PERSONAL],
        ];
    }
}
