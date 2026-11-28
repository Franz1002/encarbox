<?php

namespace App\Support;

use GdImage;
use Mike42\Escpos\EscposImage;

/**
 * Una imagen de GD lista para la impresora térmica (el talón), sin pasar por un archivo.
 *
 * La biblioteca de la impresora (mike42/escpos-php) convierte la imagen a puntos leyendo cada píxel con
 * imagecolorsforindex, que arma un arreglo por píxel, y después da otra vuelta para juntarlos de a 8. Con un talón de
 * unos 180.000 píxeles eso tardaba más de 100 ms, y registrar 45 paquetes se iba en eso (lo vio Franz el 28 de
 * noviembre: 45 paquetes de una vendedora). Aquí se hace la misma cuenta saltando lo blanco, y los bytes que van a la
 * impresora son los mismos (lo prueba RecibosTermicosTest): gris promedio de 128 o más es blanco, y lo casi
 * transparente no se imprime, como en GdEscposImage::readImageFromGdResource.
 */
final class ImagenTermica extends EscposImage
{
    private string $puntos;

    public function __construct(GdImage $imagen)
    {
        parent::__construct(null, true);

        $ancho = imagesx($imagen);
        $alto = imagesy($imagen);
        $this->setImgWidth($ancho);
        $this->setImgHeight($alto);
        $this->puntos = self::puntos($imagen, $ancho, $alto);
    }

    /**
     * Fila por fila, de a 8 píxeles por byte (el primero en el bit más alto); cada fila empieza en un byte nuevo. Es el
     * formato "raster" de ESC/POS (GS v 0).
     *
     * Los píxeles se piden a GD de una vez, como un BMP sin comprimir (3 bytes por píxel: azul, verde y rojo; las filas
     * de abajo hacia arriba), y lo blanco se salta de a filas y de a 8 píxeles comparando con una fila o un trozo blanco
     * (eso lo hace PHP por dentro, sin recorrer píxel por píxel). El talón es casi todo blanco: así tarda una fracción.
     * Lo demás, con la misma cuenta. El BMP no lleva la transparencia: sirve para una imagen opaca, como el talón; una
     * con transparencia, o si GD no da el BMP como se espera, va píxel por píxel.
     */
    private static function puntos(GdImage $imagen, int $ancho, int $alto): string
    {
        $bmp = self::bmp($imagen, $ancho, $alto);

        if ($bmp === null) {
            return self::puntosDeAUno($imagen, $ancho, $alto);
        }

        [$pixeles, $inicio, $porFila] = $bmp;
        $filaBlanca = str_repeat("\xFF", $ancho * 3);
        $ochoBlancos = str_repeat("\xFF", 24);
        $bytesPorFila = intdiv($ancho + 7, 8);
        $filaVacia = str_repeat("\0", $bytesPorFila);
        $vistos = [];
        $puntos = '';

        for ($y = 0; $y < $alto; $y++) {
            // La fila de arriba es la última del BMP
            $fila = $inicio + ($alto - 1 - $y) * $porFila;

            if (substr_compare($pixeles, $filaBlanca, $fila, $ancho * 3) === 0) {
                $puntos .= $filaVacia;

                continue;
            }

            for ($b = 0; $b < $bytesPorFila; $b++) {
                $x = $b * 8;
                $cuantos = min(8, $ancho - $x);
                $donde = $fila + $x * 3;

                if ($cuantos === 8 && substr_compare($pixeles, $ochoBlancos, $donde, 24) === 0) {
                    $puntos .= "\0";

                    continue;
                }

                // Los mismos 8 píxeles se repiten mucho (el QR, las letras): se calculan una vez
                $trozo = substr($pixeles, $donde, $cuantos * 3);

                if (isset($vistos[$trozo])) {
                    $puntos .= $vistos[$trozo];

                    continue;
                }

                $byte = 0;

                for ($k = 0; $k < $cuantos; $k++, $donde += 3) {
                    // 1 si el promedio de los tres canales es 128 o más (blanco); negro es lo otro
                    $gris = intdiv(ord($pixeles[$donde]) + ord($pixeles[$donde + 1]) + ord($pixeles[$donde + 2]), 3) >> 7;
                    $byte |= (1 - $gris) << (7 - $k);
                }

                $puntos .= $vistos[$trozo] = chr($byte);
            }
        }

        return $puntos;
    }

    /**
     * Los píxeles como BMP de 24 bits sin comprimir: [los bytes, dónde empiezan los píxeles, bytes por fila]. Null si la
     * imagen tiene transparencia o no tiene colores propios, o si GD no lo da así.
     *
     * @return array{0: string, 1: int, 2: int}|null
     */
    private static function bmp(GdImage $imagen, int $ancho, int $alto): ?array
    {
        if (! imageistruecolor($imagen) || ! function_exists('imagebmp') || self::tieneTransparencia($imagen, $ancho, $alto)) {
            return null;
        }

        ob_start();
        $bien = imagebmp($imagen, null, false);
        $bmp = (string) ob_get_clean();

        if (! $bien || strlen($bmp) < 54 || ! str_starts_with($bmp, 'BM')) {
            return null;
        }

        $cabecera = unpack('Vinicio', $bmp, 10) + unpack('Vtam/lancho/lalto/vplanos/vbits/Vcompresion', $bmp, 14);
        $porFila = intdiv(24 * $ancho + 31, 32) * 4;

        if ($cabecera['ancho'] !== $ancho || $cabecera['alto'] !== $alto || $cabecera['bits'] !== 24
            || $cabecera['compresion'] !== 0 || strlen($bmp) < $cabecera['inicio'] + $porFila * $alto) {
            return null;
        }

        return [$bmp, $cabecera['inicio'], $porFila];
    }

    /**
     * ¿Algún píxel transparente? Se mira en una muestra (las cuatro esquinas y el centro) y con la marca de GD: un talón
     * se dibuja opaco, sin guardar transparencia.
     */
    private static function tieneTransparencia(GdImage $imagen, int $ancho, int $alto): bool
    {
        foreach ([[0, 0], [$ancho - 1, 0], [0, $alto - 1], [$ancho - 1, $alto - 1], [intdiv($ancho, 2), intdiv($alto, 2)]] as [$x, $y]) {
            if (((imagecolorat($imagen, $x, $y) >> 24) & 0x7F) !== 0) {
                return true;
            }
        }

        return false;
    }

    /** Lo mismo, píxel por píxel (una imagen con paleta, o si GD cambiara su formato). */
    private static function puntosDeAUno(GdImage $imagen, int $ancho, int $alto): string
    {
        $color = imageistruecolor($imagen);
        $puntos = '';

        for ($y = 0; $y < $alto; $y++) {
            $byte = 0;
            $bit = 7;

            for ($x = 0; $x < $ancho; $x++) {
                $c = imagecolorat($imagen, $x, $y);

                if (! $color) {
                    $i = imagecolorsforindex($imagen, $c);
                    $c = ($i['alpha'] << 24) | ($i['red'] << 16) | ($i['green'] << 8) | $i['blue'];
                }

                // 1 si el promedio de los tres canales es 128 o más (blanco). Negro: 1 - eso, salvo con el alfa alto
                $gris = intdiv((($c >> 16) & 0xFF) + (($c >> 8) & 0xFF) + ($c & 0xFF), 3) >> 7;
                $negro = (1 - $gris) >> ((($c >> 24) & 0x7F) >> 6);

                $byte |= $negro << $bit;

                if (--$bit < 0) {
                    $puntos .= chr($byte);
                    $byte = 0;
                    $bit = 7;
                }
            }

            if ($bit !== 7) {
                $puntos .= chr($byte);
            }
        }

        return $puntos;
    }

    /** La biblioteca pide los puntos aquí cuando deja usar un atajo (el segundo argumento del constructor). */
    protected function getRasterFormatFromFile($filename = null)
    {
        return $this->puntos;
    }

    /** No se carga de un archivo: la imagen ya llegó en el constructor. */
    protected function loadImageData(?string $filename = null)
    {
    }
}
