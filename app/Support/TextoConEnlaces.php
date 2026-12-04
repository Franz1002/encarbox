<?php

namespace App\Support;

/**
 * Un texto con sus direcciones (https://…) que se pueden tocar, para mostrarlo como HTML (Conversaciones, 4 de
 * diciembre: los enlaces del cliente y los del sistema se veían como texto). Primero se escapa todo: lo escribió un
 * cliente y nunca puede llegar como HTML. Después, solo lo que empieza con http:// o https:// pasa a ser un enlace, en
 * otra pestaña y sin decirle a esa página de dónde se llegó.
 */
final class TextoConEnlaces
{
    public static function html(?string $texto): string
    {
        $escapado = e((string) $texto);

        return (string) preg_replace_callback('#\bhttps?://[^\s<]+#i', function (array $m): string {
            $url = $m[0];
            $sobra = '';

            // El punto o el paréntesis de cierre de la oración no son parte de la dirección
            while ($url !== '' && preg_match('/[.,;:!?)\]]$/', $url) === 1) {
                $sobra = substr($url, -1) . $sobra;
                $url = substr($url, 0, -1);
            }

            return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer nofollow">' . $url . '</a>' . $sobra;
        }, $escapado);
    }
}
