<?php

namespace App\Support;

/**
 * Lo que llega al escanear un paquete en Entregar paquete. Sirven dos QR:
 *
 * - El del talón, el adhesivo pegado al paquete: "REF-0457", el número interno del paquete
 *   (TicketTermico::imagenTalon). A propósito no lleva el código de retiro: el adhesivo lo ve cualquiera.
 * - El del ticket del destinatario: su número de paquete, "ENB-K3A7UV".
 *
 * Llegan por dos lados, y cada uno tiene su lectura:
 *
 * - leerQr(): la cámara ("Escanear") entrega el texto entero del QR, tal como lo imprime el sistema. Solo sirve eso:
 *   un QR de otro negocio que diga "PEDIDO-REF-1234" no es un talón. El del ticket es, desde el 3 de diciembre, el
 *   enlace del seguimiento (de los de antes, solo el número).
 * - leer(): el buscador, donde se escribe a mano y donde escribe un lector USB (como un teclado, terminando con Enter).
 *   Ahí hay que ser tolerante. Un lector configurado para un teclado en inglés, en una computadora con el teclado en
 *   español, cambia el guion: sale "'" (o "?" si va con mayúscula), y algunos lo dejan afuera. Y lo leído se suma a
 *   lo que ya había en el buscador: el "ENB-" con el que abre la página ("ENB-REF-0457", "ENB-ENB-K3A7UV", o
 *   "REF-0457ENB-" con el cursor al principio) o el número de la búsqueda anterior ("ENB-K3A7UVREF-0458").
 */
final class CodigoEscaneado
{
    /** Lo que puede quedar en lugar del guion: el guion, lo que sale con otro teclado, un espacio o nada. */
    private const SEPARADOR = "[-'?_ ]?";

    /** Un QR trae a lo sumo unos pocos miles de letras: lo de Encarbox entra con holgura en estas. */
    private const LARGO_MAXIMO = 500;

    /**
     * Lo que está en el buscador. ['codigo' => 'ENB-K3A7UV', 'texto' => 'ENB-K3A7UV'] para el ticket,
     * ['referencia' => 457, 'texto' => 'REF-0457'] para el talón ("texto" es como queda escrito en el buscador), o null
     * si no es ninguno de los dos.
     *
     * Lo último que se leyó está al final: el lector escribe donde está el cursor, que después de una búsqueda queda
     * detrás del número anterior. Por eso primero se mira con qué termina el texto, pegado a lo que sea; si no, en
     * cualquier parte, entre cosas que no sean letras ni números (un enlace del seguimiento con algo detrás).
     */
    public static function leer(?string $texto): ?array
    {
        $texto = self::limpio($texto);

        // Con el cursor al principio del buscador, lo leído queda antes del "ENB-" que trae la página: "REF-0457ENB-"
        if (strlen($texto) > 4 && str_ends_with($texto, 'ENB-')) {
            $texto = substr($texto, 0, -4);
        }

        return self::buscar($texto, '', '$', self::SEPARADOR)
            ?? self::buscar($texto, '(?<![A-Z0-9])', '(?![A-Z0-9])', self::SEPARADOR);
    }

    /** Lo que leyó la cámara: el QR entero, "REF-0457" o "ENB-K3A7UV". Lo mismo que leer(), o null si es otro QR. */
    public static function leerQr(?string $texto): ?array
    {
        $texto = self::limpio($texto);

        return self::buscar(self::delSeguimiento($texto) ?? $texto, '^', '$', '-');
    }

    /**
     * Desde el 3 de diciembre el QR del ticket es el enlace del seguimiento (Package::qrDelTicket):
     * "https://encarbox.org/seguimiento/ENB-K3A7UV" da "ENB-K3A7UV". Solo de este sitio (APP_URL) o de encarbox.org:
     * el mismo camino en otra dirección no es de Encarbox. Sin un enlace así, null.
     */
    private static function delSeguimiento(string $texto): ?string
    {
        if (preg_match('#^HTTPS?://([^/?\#]+)/SEGUIMIENTO/(ENB-[A-Z0-9]{6})/?$#', $texto, $m) !== 1) {
            return null;
        }

        $propios = array_filter([
            'ENCARBOX.ORG',
            strtoupper((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
        ]);

        $sitio = preg_replace('/^WWW\./', '', $m[1]);

        return in_array($sitio, $propios, true) ? $m[2] : null;
    }

    /**
     * Primero el número de paquete: uno de verdad puede llevar "REF" y cifras ("ENB-REF234"), y tiene que seguir siendo
     * ese paquete y no el talón 234. Al revés no pasa: el talón lleva al menos 4 cifras después de "REF", y con eso ya
     * no tiene la forma de un número de paquete (6 letras o números, y nada más pegado).
     */
    private static function buscar(string $texto, string $antes, string $despues, string $separador): ?array
    {
        if ($texto === '') {
            return null;
        }

        if (preg_match('/' . $antes . 'ENB' . $separador . '([A-Z0-9]{6})' . $despues . '/', $texto, $m) === 1) {
            return ['codigo' => 'ENB-' . $m[1], 'texto' => 'ENB-' . $m[1]];
        }

        if (preg_match('/' . $antes . 'REF' . $separador . '([0-9]{1,9})' . $despues . '/', $texto, $m) === 1) {
            return ['referencia' => (int) $m[1], 'texto' => 'REF-' . $m[1]];
        }

        return null;
    }

    private static function limpio(?string $texto): string
    {
        return strtoupper(mb_substr(trim((string) $texto), 0, self::LARGO_MAXIMO));
    }
}
