<?php

namespace App\Services\WhatsApp;

use App\Models\Package;
use App\Services\SeguimientoPaquete;
use App\Services\Sucursales;

/**
 * Lo que el sistema le responde al cliente por WhatsApp mientras pide su domicilio o elige recogerlo en la oficina. Lo
 * usan el webhook (ProcesadorWebhook) y el simulador del chat para grabar videos (App\Services\SimuladorChat): así el
 * simulador dice siempre lo mismo que el sistema de verdad.
 *
 * $codigo va con un espacio adelante (« ENB-K3A7UV»), o vacío si no se sabe de qué paquete se trata.
 */
final class Respuestas
{
    /** Al tocar «Quiero domicilio»: va con el botón para compartir la ubicación (CloudApi::enviarPedidoUbicacion). */
    public static function pedirUbicacion(string $codigo): string
    {
        // El botón por su nombre: debajo llega otro mensaje con «Marcar en el mapa», y «el botón de abajo» confundía
        return "Con gusto se lo llevamos. Para coordinar la entrega de su paquete{$codigo}, "
            . 'toque «Enviar ubicación» y comparta la ubicación donde desea recibirlo.';
    }

    /**
     * Al tocar «Quiero domicilio» quien ya recibió un domicilio (App\Support\DireccionAnterior): va con los botones
     * «Sí, ahí mismo» y «Otra dirección». La referencia es la que escribió el mismo cliente.
     */
    public static function preguntarMismaDireccion(string $codigo, string $referencia): string
    {
        return "Con gusto se lo llevamos. ¿Entregamos su paquete{$codigo} en la misma dirección de la vez pasada?\n\n"
            . "Referencia: {$referencia}\n\n"
            . 'Si prefiere otro lugar, toque «Otra dirección».';
    }

    /** «Otra dirección»: el pedido de la ubicación, con el botón para compartirla. */
    public static function pedirOtraUbicacion(string $codigo): string
    {
        return "Perfecto. Para coordinar la entrega de su paquete{$codigo}, "
            . 'toque «Enviar ubicación» y comparta la ubicación donde desea recibirlo.';
    }

    /** «Sí, ahí mismo»: el domicilio quedó pedido. Sin fecha: el día se confirma con el pago. */
    public static function pedidoMismaDireccion(): string
    {
        return "Listo, registramos su pedido de entrega a domicilio en la misma dirección de la vez pasada.\n\n"
            . 'Antes de la entrega le confirmaremos el costo por este medio.';
    }

    /**
     * Al recibir la ubicación de un pedido de la tienda a domicilio (9 de diciembre): la dirección ya la escribió al
     * comprar, así que no se le pide la referencia. Se la repite, para que vea con qué se lo llevamos.
     */
    public static function pedidoConDireccionDeLaTienda(string $direccion): string
    {
        return "Gracias, recibimos su ubicación. Registramos su pedido de entrega a domicilio con la dirección de su pedido: {$direccion}\n\n"
            . 'Antes de la entrega le confirmaremos el costo por este medio.';
    }

    public static function ubicacionRecibida(): string
    {
        return "Gracias, recibimos su ubicación.\n\n"
            . 'Ahora escriba una referencia del lugar (por ejemplo: casa de dos pisos, portón negro, frente a la tienda).';
    }

    /**
     * Va justo después del pedido de la ubicación, con el botón «Marcar en el mapa» (App\Services\MarcarUbicacion):
     * para quien no logra compartirla desde WhatsApp.
     */
    /**
     * Al tocar «Quiero domicilio» (21 de diciembre, como Yango: App\Services\CotizarDomicilio). Va con el botón
     * «Ver el costo y pedir», que abre el mapa: ahí ve el costo al momento y decide.
     */
    public static function cotizarEnMapa(string $codigo): string
    {
        return "Con gusto se lo llevamos. Toque «Ver el costo y pedir» y marque en el mapa dónde quiere recibir su paquete{$codigo}: "
            . 'verá al momento cuánto cuesta. Si le conviene, confirma y le enviamos el QR para pagar; si no, puede recogerlo en nuestra oficina.';
    }

    public static function marcarEnMapa(): string
    {
        return 'Si no puede compartir su ubicación, toque «Marcar en el mapa»: ahí mueve el punto hasta su casa '
            . 'y escribe una referencia.';
    }

    /**
     * Cuando marca el lugar en la página «Marcar en el mapa» (App\Services\MarcarUbicacion): que sepa que nos llegó.
     * Abajo le llega el pin del lugar que marcó, para que lo vea en el chat.
     */
    public static function lugarMarcado(string $codigo, string $referencia, bool $corrige): string
    {
        return ($corrige
                ? "Listo, actualizamos el lugar de entrega de su paquete {$codigo}. Se lo mostramos abajo."
                : "Listo, recibimos el lugar donde quiere recibir su paquete {$codigo}. Se lo mostramos abajo.")
            . "\nReferencia: {$referencia}\n\n"
            . 'Antes de la entrega le confirmaremos el costo por este medio.';
    }

    /** Después de la referencia: el domicilio quedó pedido. Sin fecha: el día se confirma con el pago. */
    public static function pedidoRegistrado(): string
    {
        return "Listo, registramos su pedido de entrega a domicilio.\n\n"
            . 'Antes de la entrega le confirmaremos el costo por este medio.';
    }

    public static function comprobanteRecibido(string $codigo): string
    {
        return "Recibimos su comprobante del paquete {$codigo}.\n\n"
            . 'Vamos a verificar el pago y le confirmaremos la entrega por este medio.';
    }

    /**
     * Dónde y cuándo retirarlo en la oficina, lo de siempre de «Recoger en oficina». Desde el 21 de diciembre, con la
     * dirección, el horario y el mapa de la sucursal del paquete (Sucursales::conDatosDe).
     */
    public static function oficina(?Package $paquete, string $codigo): string
    {
        $sitio = Sucursales::conDatosDe($paquete?->sucursal_id, fn (): array => (array) config('encarbox.sitio'));

        return "Perfecto. Puede retirar su paquete{$codigo} en nuestra oficina.\n\n"
            . "Dirección: {$sitio['direccion']}.\n"
            . "Horario: {$sitio['horario']}.\n"
            . "Ver en el mapa: {$sitio['mapa_url']}\n\n"
            // Desde el 4 de diciembre el aviso trae el QR del paquete: «Escanear» en Entregar paquete lo abre
            . 'Muestre el QR de la imagen de nuestro aviso o diga su número de paquete y su celular. '
            // Como en Entregar paquete: si retira otra persona, se anotan su nombre y su carnet
            . 'Si lo recoge otra persona, debe presentar los mismos datos y además su carnet de identidad. '
            . 'El almacenaje se paga al retirar.'
            // El seguimiento en la web (App\Services\SeguimientoPaquete), si se sabe de qué paquete se trata
            . ($paquete ? "\n\nPuede ver su paquete aquí: " . SeguimientoPaquete::enlace($paquete) : '');
    }
}
