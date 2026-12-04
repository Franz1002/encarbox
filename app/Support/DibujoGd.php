<?php

namespace App\Support;

/**
 * Ayudas para dibujar con GD lo que se arma como imagen (App\Services\CompraSegura, App\Services\TicketImagen): las
 * letras Archivo de resources/fuentes, textos medidos y centrados, rectángulos de puntas redondas y colores con
 * transparencia. La clase que la usa dibuja al doble (o más) de su tamaño y achica al final, para bordes suaves: su
 * constante K dice cuánto. Las medidas que reciben son de la imagen final.
 */
trait DibujoGd
{
    private static function fuente(string $peso): string
    {
        return resource_path("fuentes/Archivo-{$peso}.ttf");
    }

    /** GD mide las letras en puntos, a 96 por pulgada: un punto es 4/3 de píxel. */
    private static function puntos(float $px): float
    {
        return $px * self::K * 0.75;
    }

    /** Lo que mide de alto una mayúscula, para poner un texto por arriba como en el boceto. */
    private static function alturaMayuscula(string $peso, float $px): int
    {
        $caja = imagettfbbox(self::puntos($px), 0, self::fuente($peso), 'H');

        return (int) round(-$caja[7] / self::K);
    }

    private static function ancho(string $texto, string $peso, float $px): float
    {
        $caja = imagettfbbox(self::puntos($px), 0, self::fuente($peso), $texto);

        return ($caja[2] - $caja[0]) / self::K;
    }

    /** Un texto desde $x, con su línea de base en $base. */
    private static function texto(\GdImage $imagen, string $texto, string $peso, float $px, array $color, float $x, float $base): void
    {
        imagettftext($imagen, self::puntos($px), 0, (int) round($x * self::K), (int) round($base * self::K), self::color($imagen, $color), self::fuente($peso), $texto);
    }

    /** Un texto centrado en $cx; si no entra en $max, más chico (hasta $minimo) y, si igual no entra, cortado con «…». */
    private static function textoCentrado(\GdImage $imagen, string $texto, string $peso, float $px, array $color, float $cx, float $base, float $max, ?float $minimo = null): void
    {
        $minimo ??= $px;

        while ($px > $minimo && self::ancho($texto, $peso, $px) > $max) {
            $px -= 2;
        }

        $texto = self::ajustar($texto, $peso, $px, $max);
        self::texto($imagen, $texto, $peso, $px, $color, $cx - self::ancho($texto, $peso, $px) / 2, $base);
    }

    /** Un texto con las letras separadas ($em, como el letter-spacing del boceto), centrado en $cx. */
    private static function espaciado(\GdImage $imagen, string $texto, string $peso, float $px, array $color, float $cx, float $base, float $em): void
    {
        $letras = mb_str_split($texto);
        $anchos = array_map(fn (string $letra): float => self::avance($letra, $peso, $px), $letras);
        $x = $cx - (array_sum($anchos) + $em * $px * (count($letras) - 1)) / 2;

        foreach ($letras as $i => $letra) {
            self::texto($imagen, $letra, $peso, $px, $color, $x, $base);
            $x += $anchos[$i] + $em * $px;
        }
    }

    /** Lo que avanza una letra (un espacio no tiene dibujo: se mide entre dos letras). */
    private static function avance(string $letra, string $peso, float $px): float
    {
        return self::ancho('H' . $letra . 'H', $peso, $px) - self::ancho('HH', $peso, $px);
    }

    /** El texto cortado con «…» si no entra en $max. */
    private static function ajustar(string $texto, string $peso, float $px, float $max): string
    {
        if (self::ancho($texto, $peso, $px) <= $max) {
            return $texto;
        }

        while (mb_strlen($texto) > 1 && self::ancho($texto . '…', $peso, $px) > $max) {
            $texto = rtrim(mb_substr($texto, 0, -1));
        }

        return $texto . '…';
    }

    /** El nombre sin lo que la letra no tiene (emojis, símbolos): GD los dibujaría como cuadraditos. */
    private static function limpio(string $texto): string
    {
        $texto = (string) preg_replace('/[^\p{Latin}\p{N}\p{P}\p{Zs}\p{Sc}+]/u', '', $texto);

        return trim((string) preg_replace('/\s+/u', ' ', $texto));
    }


    private static function circulo(\GdImage $imagen, float $cx, float $cy, float $radio, array $color, float $opacidad = 1): void
    {
        $d = (int) round(2 * $radio * self::K);
        imagefilledellipse($imagen, (int) round($cx * self::K), (int) round($cy * self::K), $d, $d, self::color($imagen, $color, $opacidad));
    }

    /** Un rectángulo de puntas redondas, en una sola figura: con transparencia, nada se pinta dos veces. */
    private static function rectangulo(\GdImage $imagen, float $x, float $y, float $ancho, float $alto, float $radio, array $color, float $opacidad = 1): void
    {
        $puntos = [];
        $esquinas = [
            [$x + $ancho - $radio, $y + $radio, -90],
            [$x + $ancho - $radio, $y + $alto - $radio, 0],
            [$x + $radio, $y + $alto - $radio, 90],
            [$x + $radio, $y + $radio, 180],
        ];

        foreach ($esquinas as [$cx, $cy, $desde]) {
            for ($paso = 0; $paso <= 12; $paso++) {
                $angulo = deg2rad($desde + $paso * 90 / 12);
                $puntos[] = (int) round(($cx + $radio * cos($angulo)) * self::K);
                $puntos[] = (int) round(($cy + $radio * sin($angulo)) * self::K);
            }
        }

        imagefilledpolygon($imagen, $puntos, self::color($imagen, $color, $opacidad));
    }

    /** Una imagen cuadrada recortada en un círculo de borde suave. */
    private static function enCirculo(\GdImage $imagen, \GdImage $cuadrada, float $cx, float $cy, float $radio): void
    {
        $lado = (int) round(2 * $radio * self::K);
        $circulo = imagecreatetruecolor($lado, $lado);
        imagealphablending($circulo, false);
        imagesavealpha($circulo, true);
        imagecopyresampled($circulo, $cuadrada, 0, 0, 0, 0, $lado, $lado, imagesx($cuadrada), imagesy($cuadrada));

        $centro = ($lado - 1) / 2;
        $r = $lado / 2;

        for ($y = 0; $y < $lado; $y++) {
            for ($x = 0; $x < $lado; $x++) {
                $borde = $r - sqrt(($x - $centro) ** 2 + ($y - $centro) ** 2);

                if ($borde >= 1) {
                    continue;
                }

                $c = imagecolorat($circulo, $x, $y);
                $transparencia = $borde <= 0 ? 127 : (int) round(127 - $borde * (127 - (($c >> 24) & 0x7F)));
                imagesetpixel($circulo, $x, $y, ($c & 0xFFFFFF) | ($transparencia << 24));
            }
        }

        imagecopy($imagen, $circulo, (int) round(($cx - $radio) * self::K), (int) round(($cy - $radio) * self::K), 0, 0, $lado, $lado);
        imagedestroy($circulo);
    }

    /** @param  array{int, int, int}  $color */
    private static function color(\GdImage $imagen, array $color, float $opacidad = 1): int
    {
        return imagecolorallocatealpha($imagen, $color[0], $color[1], $color[2], (int) round(127 * (1 - max(0, min(1, $opacidad)))));
    }

    /**
     * @param  array{int, int, int}  $a
     * @param  array{int, int, int}  $b
     * @return array{int, int, int}
     */
    private static function mezcla(array $a, array $b, float $cuanto): array
    {
        return [
            (int) round($a[0] + ($b[0] - $a[0]) * $cuanto),
            (int) round($a[1] + ($b[1] - $a[1]) * $cuanto),
            (int) round($a[2] + ($b[2] - $a[2]) * $cuanto),
        ];
    }
}
