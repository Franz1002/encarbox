<?php

namespace App\Services;

use App\Models\Package;
use App\Models\Vendedor;
use App\Support\Telefono;
use App\Support\DibujoGd;
use App\Support\NombreYApellido;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use RuntimeException;

/**
 * El ticket del aviso como imagen (4 de diciembre, a pedido de Franz: el PDF del aviso «parece muy oculto y la gente no
 * lo ve»). Va arriba del aviso de WhatsApp, en la plantilla con imagen (App\Services\WhatsApp\PlantillasNuevas::AVISO_IMAGEN),
 * y se ve en el chat sin abrir nada: el número de paquete grande, de quién es y que se lo podemos llevar.
 *
 * 1200 × 628 (1,91 a 1, lo que WhatsApp muestra entero arriba de una plantilla), dibujada con GD al doble y achicada.
 * No lleva el celular ni el casillero: solo el primer nombre del destinatario, el remitente y el número de paquete, lo
 * mismo que dice el texto del aviso. Al cliente, de usted.
 */
final class TicketImagen
{
    use DibujoGd;

    public const ANCHO = 1200;

    public const ALTO = 820;

    private const K = 2;

    private const AZUL = [0, 17, 71];

    private const VERDE = [0, 224, 160];

    private const TINTA = [11, 27, 77];

    private const TINTA_2 = [74, 88, 133];

    private const CLARO = [200, 210, 238];

    private const BLANCO = [255, 255, 255];

    /** La imagen en PNG. */
    public static function png(Package $paquete): string
    {
        $imagen = imagecreatetruecolor(self::ANCHO * self::K, self::ALTO * self::K);
        imagealphablending($imagen, true);
        imagefill($imagen, 0, 0, self::color($imagen, self::AZUL));

        // Un círculo verde, apenas, detrás de lo de la derecha: el mismo fondo del sitio
        self::circulo($imagen, 1060, 90, 260, self::VERDE, 0.10);

        self::cabecera($imagen);
        // Con logo, el saludo deja lugar a su círculo
        self::saludo($imagen, $paquete, self::logoDelVendedor($imagen, $paquete) ? 520 : 640);
        self::numero($imagen, (string) $paquete->codigo);
        self::qr($imagen, $paquete);
        self::domicilio($imagen);

        $final = imagecreatetruecolor(self::ANCHO, self::ALTO);
        imagecopyresampled($final, $imagen, 0, 0, 0, 0, self::ANCHO, self::ALTO, self::ANCHO * self::K, self::ALTO * self::K);
        imagedestroy($imagen);

        ob_start();
        imagepng($final, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($final);

        if ($png === '') {
            throw new RuntimeException('No se pudo armar la imagen del ticket.');
        }

        return $png;
    }

    public static function nombreArchivo(Package $paquete): string
    {
        return 'Encarbox-' . $paquete->codigo . '.png';
    }

    /** El cubo y «ENCARBOX», arriba a la izquierda, y «Paquete recibido» a la derecha. */
    private static function cabecera(\GdImage $imagen): void
    {
        $cubo = @imagecreatefrompng(public_path('img/pwa/icono-512.png'));

        if ($cubo !== false) {
            imagecopyresampled($imagen, $cubo, 56 * self::K, 40 * self::K, 0, 0, 64 * self::K, 64 * self::K, imagesx($cubo), imagesy($cubo));
            imagedestroy($cubo);
        }

        self::texto($imagen, 'ENCARBOX', 'Titulo', 34, self::BLANCO, 136, 86);

        $rotulo = 'PAQUETE RECIBIDO';
        $ancho = self::ancho($rotulo, 'Fuerte', 20) + 48;
        self::rectangulo($imagen, 1144 - $ancho, 48, $ancho, 48, 24, self::VERDE);
        self::texto($imagen, $rotulo, 'Fuerte', 20, self::AZUL, 1144 - $ancho + 24, 80);
    }

    /** «Hola, María», «Tiene un paquete» grande y, debajo, de quién. */
    private static function saludo(\GdImage $imagen, Package $paquete, float $max): void
    {
        $nombre = self::limpio(explode(' ', trim(NombreYApellido::de((string) $paquete->destinatario_nombre)))[0] ?? '');
        $remitente = self::limpio((string) $paquete->remitente_nombre);

        if ($nombre !== '') {
            self::texto($imagen, self::ajustar('Hola, ' . $nombre, 'Medio', 28, $max), 'Medio', 28, self::CLARO, 56, 150);
        }

        self::texto($imagen, 'Tiene un paquete', 'Fuerte', $max < 640 ? 49 : 56, self::BLANCO, 56, 208);

        if ($remitente !== '') {
            self::texto($imagen, self::ajustar('Se lo envió ' . $remitente, 'Medio', 28, $max), 'Medio', 28, self::CLARO, 56, 252);
        }
    }

    /**
     * El logo del vendedor que lo envió, en un círculo con borde blanco, si lo tiene. Solo busca: no anota a nadie
     * (Vendedor::delPaquete lo haría). Si algo falla, la imagen sale sin logo.
     */
    private static function logoDelVendedor(\GdImage $imagen, Package $paquete): bool
    {
        try {
            $telefono = Telefono::normalizar($paquete->remitente_telefono);
            $vendedor = $telefono !== null ? Vendedor::query()->where('telefono', $telefono)->first() : null;
            $archivo = $vendedor !== null ? LogoVendedor::archivo($vendedor, 'icono-512') : null;
            $logo = $archivo !== null ? @imagecreatefrompng($archivo) : false;
        } catch (\Throwable) {
            $logo = false;
        }

        if ($logo === false) {
            return false;
        }

        self::circulo($imagen, 652, 204, 52, self::BLANCO);
        self::enCirculo($imagen, $logo, 652, 204, 48);
        imagedestroy($logo);

        return true;
    }

    /** La tarjeta blanca con el número de paquete, grande: lo que dice al recogerlo. */
    private static function numero(\GdImage $imagen, string $codigo): void
    {
        self::rectangulo($imagen, 56, 290, 640, 236, 28, self::BLANCO);
        self::texto($imagen, 'NÚMERO DE PAQUETE', 'Fuerte', 20, self::TINTA_2, 92, 340);
        // El número nunca se corta: con letras anchas, más chico
        self::textoCentrado($imagen, $codigo, 'Titulo', 84, self::TINTA, 56 + 320, 444, 590, 40);
        self::texto($imagen, 'Díganos este número y su celular al recogerlo.', 'Medio', 21, self::TINTA_2, 92, 496);
    }

    /**
     * A la derecha, el QR en su tarjeta blanca. El borde blanco es el margen que pide el lector: con menos de unos
     * 28 px arriba, la imagen entera no se leía (se probó con qr-scanner, el lector de «Escanear»). Si no se puede armar,
     * la tarjeta queda con el número: la imagen sale igual.
     */
    private static function qr(\GdImage $imagen, Package $paquete): void
    {
        self::rectangulo($imagen, 728, 112, 416, 418, 28, self::BLANCO);

        try {
            $png = (new PngWriter())->write(new QrCode(data: $paquete->qrDelTicket(), size: 600, margin: 0))->getString();
            $qr = @imagecreatefromstring($png);
        } catch (\Throwable) {
            $qr = false;
        }

        if ($qr !== false) {
            imagecopyresampled($imagen, $qr, 768 * self::K, 140 * self::K, 0, 0, 336 * self::K, 336 * self::K, imagesx($qr), imagesy($qr));
            imagedestroy($qr);
        }

        self::textoCentrado($imagen, 'Muéstrelo al recogerlo', 'Fuerte', 21, self::TINTA_2, 936, 514, 380);
    }

    /** Abajo, a todo el ancho: que se lo podemos llevar, con el botón de abajo. */
    private static function domicilio(\GdImage $imagen): void
    {
        self::rectangulo($imagen, 56, 566, 1088, 206, 28, self::VERDE, 0.14);
        self::rectangulo($imagen, 56, 566, 1088, 8, 4, self::VERDE);

        self::texto($imagen, '¿Prefiere no venir?', 'Fuerte', 38, self::BLANCO, 96, 650);
        // A donde esté, no solo a su casa (21 de diciembre, lo pidió Franz): en 38 y no 44, para que no llegue al botón
        self::texto($imagen, 'Se lo llevamos a donde esté.', 'Fuerte', 38, self::VERDE, 96, 708);

        self::rectangulo($imagen, 728, 604, 380, 76, 38, self::VERDE);
        self::textoCentrado($imagen, 'Quiero domicilio', 'Fuerte', 32, self::AZUL, 728 + 190, 654, 340);

        self::textoCentrado($imagen, 'Toque el botón de abajo', 'Medio', 22, self::CLARO, 728 + 190, 722, 400);
        self::textoCentrado($imagen, 'en este mensaje.', 'Medio', 22, self::CLARO, 728 + 190, 750, 400);
    }
}
