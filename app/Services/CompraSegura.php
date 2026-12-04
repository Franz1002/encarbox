<?php

namespace App\Services;

use App\Models\Vendedor;
use App\Support\DibujoGd;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * La imagen «Compra segura con Encarbox» para los estados de WhatsApp (2 de diciembre, la A4 de las promociones).
 * Franz vio los bocetos y eligió, por ahora, solo la del estado (1080 × 1920), para subirla a los estados de la
 * oficina: la de Encarbox, sin vendedor, y la de cada vendedor, con su nombre y su logo (App\Services\LogoVendedor;
 * sin logo, sus iniciales), para mostrar a los vendedores que trabajan con Encarbox. Sin QR. Las bajan administradores
 * y caja desde Vendedores. Los sellos para el live y la imagen para los grupos quedaron para después.
 *
 * Se dibuja con GD, como el boceto que aprobó (las medidas de abajo son las suyas, en píxeles de la imagen), al doble de
 * su tamaño, y se achica al final: así los bordes redondos y las letras quedan suaves. Las letras son las del sitio
 * (Archivo, en resources/fuentes, sacada de public/fonts en cinco pesos fijos); los íconos están en
 * resources/imagenes/compra-segura. Solo dice lo que hace Encarbox (guardar, avisar, llevar y el seguimiento): nada
 * del pago del producto, para que «Compra segura» no se entienda como una garantía que no damos. Al cliente, de usted.
 */
final class CompraSegura
{
    use DibujoGd;

    public const ANCHO = 1080;

    public const ALTO = 1920;

    /** Las cuatro ventajas de la tarjeta blanca: el ícono, lo que se dice y debajo, más chico. */
    public const VENTAJAS = [
        ['caja', 'Su pedido, guardado y seguro', 'en la oficina de Encarbox'],
        ['mensaje', 'Le avisamos por WhatsApp', 'apenas llega su pedido'],
        ['camion', 'Retírelo o pida domicilio', 'se lo llevamos a su casa'],
        ['buscar', 'Siga su paquete', 'en encarbox.org'],
    ];

    /** Se dibuja al doble y se achica al final. */
    private const K = 2;

    private const AZUL = [0, 17, 71];

    private const VERDE = [0, 224, 160];

    private const VERDE_CLARO = [53, 239, 185];

    private const TINTA = [11, 27, 77];

    private const TINTA_2 = [74, 88, 133];

    private const CLARO = [200, 210, 238];

    private const LINEA = [219, 227, 243];

    private const FONDO_ICONO = [227, 250, 242];

    private const BLANCO = [255, 255, 255];

    /** La imagen en PNG: la de un vendedor o, sin vendedor, la de Encarbox. */
    public static function imagen(?Vendedor $vendedor = null): string
    {
        $imagen = imagecreatetruecolor(self::ANCHO * self::K, self::ALTO * self::K);
        imagealphablending($imagen, true);

        self::fondo($imagen);

        if ($vendedor !== null) {
            self::vendedor($imagen, $vendedor);
        } else {
            self::encarbox($imagen);
        }

        self::titular($imagen);
        self::tarjeta($imagen);
        self::pie($imagen);

        $final = imagecreatetruecolor(self::ANCHO, self::ALTO);
        imagecopyresampled($final, $imagen, 0, 0, 0, 0, self::ANCHO, self::ALTO, self::ANCHO * self::K, self::ALTO * self::K);
        imagedestroy($imagen);

        ob_start();
        imagepng($final, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($final);

        if ($png === '') {
            throw new RuntimeException('No se pudo armar la imagen.');
        }

        return $png;
    }

    /** «compra-segura-tienda-sol.png», o «compra-segura-encarbox.png» sin vendedor. */
    public static function nombreArchivo(?Vendedor $vendedor = null): string
    {
        $nombre = $vendedor !== null ? Str::slug($vendedor->nombre) : '';

        return 'compra-segura-' . ($nombre !== '' ? Str::limit($nombre, 40, '') : 'encarbox') . '.png';
    }

    /** El horario corto, de la configuración (sitio.horarios): «Lun a vie 9:00–19:00 · Sáb 9:00–17:00 · Dom 9:00–14:00». */
    public static function horario(): string
    {
        $cortos = ['Lunes a viernes' => 'Lun a vie', 'Sábados' => 'Sáb', 'Domingos' => 'Dom'];
        $hora = fn (string $h): string => ltrim(substr($h, 0, 2), '0') . substr($h, 2);

        return collect((array) config('encarbox.sitio.horarios', []))
            ->map(fn (array $tramo): string => ($cortos[$tramo['dias']] ?? mb_substr((string) $tramo['dias'], 0, 3))
                . ' ' . $hora((string) $tramo['abre']) . '–' . $hora((string) $tramo['cierra']))
            ->implode(' · ');
    }

    /** Las iniciales del vendedor, para el círculo cuando no tiene logo: «Tienda Sol» → «TS». */
    public static function iniciales(string $nombre): string
    {
        preg_match_all('/\p{L}+/u', $nombre, $palabras);

        return mb_strtoupper(implode('', array_map(
            fn (string $palabra): string => mb_substr($palabra, 0, 1),
            array_slice($palabras[0], 0, 2),
        )));
    }

    // ---------- Las partes, de arriba abajo ----------

    /** El azul, con un brillo verde arriba a la derecha y unas rayas finas arriba que se desvanecen. */
    private static function fondo(\GdImage $imagen): void
    {
        $ancho = self::ANCHO * self::K;
        $alto = self::ALTO * self::K;

        // El brillo, calculado en chico y agrandado: así sale parejo y rápido
        $paso = 8;
        $chico = imagecreatetruecolor(intdiv($ancho, $paso), intdiv($alto, $paso));
        [$cx, $cy, $radio] = [994 * self::K / $paso, 115 * self::K / $paso, 700 * self::K / $paso];

        for ($y = 0; $y < imagesy($chico); $y++) {
            for ($x = 0; $x < imagesx($chico); $x++) {
                $a = 0.34 * max(0, 1 - sqrt(($x - $cx) ** 2 + ($y - $cy) ** 2) / $radio);
                imagesetpixel($chico, $x, $y, self::color($chico, self::mezcla(self::AZUL, self::VERDE, $a)));
            }
        }

        imagecopyresampled($imagen, $chico, 0, 0, 0, 0, $ancho, $alto, imagesx($chico), imagesy($chico));
        imagedestroy($chico);

        // Las rayas: en diagonal, cada 46 píxeles, solo arriba y cada vez más tenues
        $hasta = 653;
        imagesetthickness($imagen, 2 * self::K);

        for ($c = 0.0; $c < self::ANCHO + $hasta; $c += 46 * M_SQRT2) {
            for ($y = 0; $y < $hasta; $y += 24) {
                $y2 = min($hasta, $y + 24);
                $a = 0.05 * (1 - (($y + $y2) / 2) / $hasta);
                imageline(
                    $imagen,
                    (int) round(($c - $y) * self::K), $y * self::K,
                    (int) round(($c - $y2) * self::K), $y2 * self::K,
                    self::color($imagen, self::BLANCO, $a),
                );
            }
        }

        imagesetthickness($imagen, 1);
    }

    /** Arriba: su logo (o sus iniciales) en un círculo con dos anillos, «PEDIDOS DE» y su nombre. */
    private static function vendedor(\GdImage $imagen, Vendedor $vendedor): void
    {
        [$cx, $cy] = [540, 288];

        self::circulo($imagen, $cx, $cy, 112, self::VERDE, 0.18);
        self::circulo($imagen, $cx, $cy, 100, self::BLANCO, 0.12);

        $logo = LogoVendedor::archivo($vendedor, 'icono-512');
        $iniciales = self::iniciales((string) $vendedor->nombre);

        if ($logo !== null && ($icono = @imagecreatefrompng($logo)) !== false) {
            self::enCirculo($imagen, $icono, $cx, $cy, 88);
            imagedestroy($icono);
        } elseif ($iniciales !== '') {
            self::circulo($imagen, $cx, $cy, 88, self::VERDE);
            self::textoCentrado($imagen, $iniciales, 'Titulo', 70, self::AZUL, $cx, 288 + 25, 150);
        } else {
            self::cuboDeEncarbox($imagen);
        }

        self::espaciado($imagen, 'PEDIDOS DE', 'Medio', 26, self::CLARO, 540 - 4, 444, 0.32);
        self::textoCentrado($imagen, self::limpio((string) $vendedor->nombre), 'Fuerte', 64, self::BLANCO, 540, 513, 952, 40);
    }

    /** Arriba, sin vendedor: el cubo de Encarbox y «¿Compra por internet? Que se lo envíen a Encarbox». */
    private static function encarbox(\GdImage $imagen): void
    {
        self::cuboDeEncarbox($imagen);
        self::espaciado($imagen, '¿COMPRA POR INTERNET?', 'Medio', 26, self::CLARO, 540 - 4, 444, 0.32);
        self::textoCentrado($imagen, 'Que se lo envíen a Encarbox', 'Fuerte', 54, self::BLANCO, 540, 505, 952);
    }

    /** El ícono de la app de Encarbox, en un cuadrado redondeado con dos anillos. */
    private static function cuboDeEncarbox(\GdImage $imagen): void
    {
        self::rectangulo($imagen, 452 - 24, 200 - 24, 176 + 48, 176 + 48, 64, self::VERDE, 0.16);
        self::rectangulo($imagen, 452 - 12, 200 - 12, 176 + 24, 176 + 24, 52, self::BLANCO, 0.10);

        $cubo = @imagecreatefrompng(public_path('img/pwa/icono-512.png'));

        if ($cubo !== false) {
            imagecopyresampled($imagen, $cubo, 452 * self::K, 200 * self::K, 0, 0, 176 * self::K, 176 * self::K, imagesx($cubo), imagesy($cubo));
            imagedestroy($cubo);
        }
    }

    /** «COMPRA SEGURA», grande, y debajo «con» y el logo de Encarbox. */
    private static function titular(\GdImage $imagen): void
    {
        self::texto($imagen, 'COMPRA', 'Titulo', 138, self::BLANCO, 80, 695);
        self::texto($imagen, 'SEGURA', 'Titulo', 138, self::BLANCO, 80, 819);
        self::texto($imagen, 'con', 'Fuerte', 62, self::VERDE_CLARO, 80, 931);

        $marca = @imagecreatefrompng(public_path('img/logo-documentos.png'));

        if ($marca !== false) {
            $alto = 96;
            $ancho = (int) round(imagesx($marca) * $alto / imagesy($marca));
            imagecopyresampled($imagen, $marca, 231 * self::K, 862 * self::K, 0, 0, $ancho * self::K, $alto * self::K, imagesx($marca), imagesy($marca));
            imagedestroy($marca);
        }
    }

    /** La tarjeta blanca con las cuatro ventajas. */
    private static function tarjeta(\GdImage $imagen): void
    {
        self::rectangulo($imagen, 64, 1022, 952, 534, 44, self::BLANCO);

        foreach (self::VENTAJAS as $i => [$icono, $titulo, $detalle]) {
            $y = 1054 + 128 * $i;

            if ($i > 0) {
                imagefilledrectangle($imagen, 108 * self::K, ($y - 22) * self::K, 972 * self::K, ($y - 20) * self::K - 1, self::color($imagen, self::LINEA));
            }

            self::rectangulo($imagen, 108, $y, 86, 86, 28, self::FONDO_ICONO);
            self::icono($imagen, $icono, 108 + 16, $y + 16, 54);

            self::texto($imagen, $titulo, 'Negrita', 38, self::TINTA, 222, 1061 + 128 * $i + self::alturaMayuscula('Negrita', 38));
            self::texto($imagen, $detalle, 'Texto', 30, self::TINTA_2, 222, 1130 + 128 * $i);
        }
    }

    /** Abajo: la dirección y el horario, de la configuración. */
    private static function pie(\GdImage $imagen): void
    {
        self::icono($imagen, 'pin', 80, 1620, 42);
        self::texto($imagen, self::ajustar((string) config('encarbox.sitio.direccion'), 'Texto', 31, 860), 'Texto', 31, self::BLANCO, 140, 1629 + self::alturaMayuscula('Texto', 31));

        self::icono($imagen, 'reloj', 80, 1678, 42);
        self::texto($imagen, self::ajustar(self::horario(), 'Texto', 28, 860), 'Texto', 28, self::CLARO, 140, 1708);
    }

    // ---------- Ayudas para dibujar: App\Support\DibujoGd ----------

    private static function icono(\GdImage $imagen, string $nombre, float $x, float $y, float $lado): void
    {
        $icono = @imagecreatefrompng(resource_path("imagenes/compra-segura/{$nombre}.png"));

        if ($icono === false) {
            return;
        }

        imagecopyresampled($imagen, $icono, (int) round($x * self::K), (int) round($y * self::K), 0, 0, (int) round($lado * self::K), (int) round($lado * self::K), imagesx($icono), imagesy($icono));
        imagedestroy($icono);
    }
}
