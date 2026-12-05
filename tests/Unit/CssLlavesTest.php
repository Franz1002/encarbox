<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Cada `{` de los estilos tiene su `}` (5 de diciembre: al juntar dos ramas, a una regla de registro.css le faltó la suya
 * y las sugerencias del remitente salieron sin estilo, sin que ninguna prueba lo viera).
 */
class CssLlavesTest extends TestCase
{
    public function test_cada_llave_de_los_estilos_se_cierra(): void
    {
        $archivos = glob(dirname(__DIR__, 2) . '/public/css/*.css');
        $this->assertNotEmpty($archivos);

        foreach ($archivos as $archivo) {
            // Sin los comentarios ni el texto entre comillas, que pueden llevar llaves
            $css = preg_replace(['#/\*.*?\*/#s', '/"(?:[^"\\\\]|\\\\.)*"/', "/'(?:[^'\\\\]|\\\\.)*'/"], '', (string) file_get_contents($archivo));
            $llaves = preg_replace('/[^{}]/', '', $css);
            $nivel = 0;
            $minimo = 0;

            foreach (str_split($llaves) as $llave) {
                $nivel += $llave === '{' ? 1 : -1;
                $minimo = min($minimo, $nivel);
            }

            $this->assertSame(0, $minimo, basename($archivo) . ': una } de más');
            $this->assertSame(0, $nivel, basename($archivo) . ': falta cerrar una {');
        }
    }
}
