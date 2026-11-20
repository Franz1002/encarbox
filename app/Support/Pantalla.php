<?php

namespace App\Support;

/**
 * Qué pantalla tiene quien está usando el panel.
 *
 * El servidor no ve el tamaño de la pantalla: se lo dice el navegador con una marca (una "cookie")
 * que pone resources/views/pwa/head.blade.php al abrir cada página. Sirve para decidir cómo se
 * arma una lista (tarjetas en el celular, tabla en la computadora). Nunca para permisos:
 * esa marca la puede cambiar cualquiera desde su navegador.
 */
class Pantalla
{
    /** El nombre de la marca. Vale "1" en un celular y "0" en una pantalla más ancha. */
    public const MARCA = 'eb_movil';

    /** Hasta este ancho, en píxeles, se trata como celular. Una tableta o el celular acostado ya no. */
    public const ANCHO_CELULAR = 767;

    public static function esCelular(): bool
    {
        // Se lee directo de PHP: Laravel descarta las cookies que no cifró él mismo
        $marca = $_COOKIE[self::MARCA] ?? null;

        if ($marca === '1' || $marca === '0') {
            return $marca === '1';
        }

        // Sin marca todavía (la primera visita, o un celular que pasó días sin abrir el panel):
        // los navegadores de celular se presentan con "Mobi". Las computadoras y las tabletas no,
        // salvo algunos iPad, que por eso se apartan por su nombre.
        $navegador = (string) request()->userAgent();

        return str_contains($navegador, 'Mobi') && ! str_contains($navegador, 'iPad');
    }
}
