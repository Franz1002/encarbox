<?php

namespace App\Services;

use App\Models\Package;
use App\Models\Vendedor;
use App\Support\Telefono;
use App\Support\DibujoGd;
use App\Support\Fiestas;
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
 *
 * En Navidad y Año Nuevo lleva adornos, en las mismas fechas que el sitio (App\Support\Fiestas; 23 de diciembre, a pedido
 * de Franz, 1A): sin ningún saludo escrito, porque la plantilla está aprobada como aviso de servicio y Meta cuenta los
 * saludos de fiestas como publicidad. Van detrás de todo: nada tapa el número ni el QR.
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

    /** La imagen en PNG. Sin adornos en la de ejemplo que mira Meta al crear una plantilla. */
    public static function png(Package $paquete, bool $conFiestas = true): string
    {
        $imagen = imagecreatetruecolor(self::ANCHO * self::K, self::ALTO * self::K);
        imagealphablending($imagen, true);
        imagefill($imagen, 0, 0, self::color($imagen, self::AZUL));

        // Un círculo verde, apenas, detrás de lo de la derecha: el mismo fondo del sitio
        self::circulo($imagen, 1060, 90, 260, self::VERDE, 0.10);

        $fiesta = $conFiestas ? Fiestas::hoy() : null;

        if ($fiesta !== null) {
            self::adornos($imagen, $fiesta);
        }

        self::cabecera($imagen);

        if ($fiesta !== null) {
            self::gorrito($imagen, $fiesta);
        }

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

    /** Las luces de arriba y, detrás de todo, la nieve o los fuegos. */
    private static function adornos(\GdImage $imagen, string $fiesta): void
    {
        $navidad = $fiesta === 'navidad';
        $focos = $navidad ? [[255, 77, 94], [255, 210, 74], self::VERDE, [77, 179, 255]] : [[255, 210, 74], self::VERDE, [255, 243, 196], self::VERDE];

        if (! $navidad) {
            foreach ([[640, 104, 74, self::VERDE], [500, 74, 40, [255, 210, 74]], [776, 78, 34, [255, 210, 74]], [26, 548, 34, self::VERDE], [1172, 548, 30, [255, 210, 74]], [712, 548, 24, [255, 243, 196]]] as [$x, $y, $radio, $color]) {
                self::fuego($imagen, $x, $y, $radio, $color);
            }
        }

        // Nieve o papelitos, siempre en los mismos lugares. Donde va un texto, más chicos y apagados: que no parezcan un punto
        foreach (self::regados($navidad ? 110 : 60) as $i => [$x, $y, $azar]) {
            $conTexto = ($x > 40 && $x < 700 && $y > 110 && $y < 265) || ($x > 125 && $x < 410 && $y < 100) || ($x > 80 && $x < 1115 && $y > 590 && $y < 765);
            self::circulo($imagen, $x, $y, $conTexto ? 1.6 : 2 + 3.4 * $azar, $navidad ? self::BLANCO : $focos[$i % 4], $conTexto ? 0.25 : 0.45 + 0.45 * $azar);
        }

        // El cable, en cuatro ondas, con un foco cada 60
        $cable = fn (float $x): float => 2 + 12 * abs(sin(M_PI * $x / 300));
        imagesetthickness($imagen, 2 * self::K);

        for ($x = 0; $x < self::ANCHO; $x += 6) {
            imageline($imagen, $x * self::K, (int) round($cable($x) * self::K), ($x + 6) * self::K, (int) round($cable($x + 6) * self::K), self::color($imagen, [92, 110, 170]));
        }

        imagesetthickness($imagen, 1);

        for ($i = 0, $x = 30; $x < self::ANCHO; $i++, $x += 60) {
            // Ahí va el gorrito del logo
            if ($x === 90) {
                continue;
            }

            $y = $cable($x) + 14;
            self::circulo($imagen, $x, $y, 15, $focos[$i % 4], 0.22);
            self::rectangulo($imagen, $x - 4, $y - 14, 8, 7, 2, [140, 154, 200]);
            self::circulo($imagen, $x, $y, 8, $focos[$i % 4]);
        }
    }

    /** Un fuego artificial: rayos desde el centro, con un punto en la punta. */
    private static function fuego(\GdImage $imagen, float $cx, float $cy, float $radio, array $color): void
    {
        imagesetthickness($imagen, (int) round(max(2, $radio / 22) * self::K));

        for ($i = 0; $i < 14; $i++) {
            [$dx, $dy] = [cos($i * M_PI / 7), sin($i * M_PI / 7)];
            $largo = $radio * ($i % 2 === 0 ? 1 : 0.72);
            imageline($imagen, (int) round(($cx + $dx * $largo * 0.4) * self::K), (int) round(($cy + $dy * $largo * 0.4) * self::K),
                (int) round(($cx + $dx * $largo * 0.86) * self::K), (int) round(($cy + $dy * $largo * 0.86) * self::K), self::color($imagen, $color, 0.75));
            self::circulo($imagen, $cx + $dx * $largo, $cy + $dy * $largo, max(2, $radio / 20), $color);
        }

        imagesetthickness($imagen, 1);
    }

    /**
     * Lugares regados por la imagen, siempre los mismos: no toca el azar de PHP, y dos avisos iguales dan la misma imagen.
     *
     * @return list<array{0: float, 1: float, 2: float}> x, y y un número de 0 a 1
     */
    private static function regados(int $cuantos): array
    {
        $parte = fn (float $n): float => $n - floor($n);

        return array_map(fn (int $i): array => [
            $parte($i * 0.7548776662) * self::ANCHO,
            44 + $parte($i * 0.5698402910) * (self::ALTO - 44),
            $parte($i * 0.6180339887),
        ], range(1, $cuantos));
    }

    /** El gorrito del logo (public/img/fiestas). Si no se puede leer, la imagen sale sin él. */
    private static function gorrito(\GdImage $imagen, string $fiesta): void
    {
        $gorro = @imagecreatefrompng(public_path("img/fiestas/gorro-{$fiesta}.png"));

        if ($gorro === false) {
            return;
        }

        $ancho = 46;
        imagecopyresampled($imagen, $gorro, 70 * self::K, 26 * self::K, 0, 0, $ancho * self::K, (int) round($ancho * self::K * imagesy($gorro) / imagesx($gorro)), imagesx($gorro), imagesy($gorro));
        imagedestroy($gorro);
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
