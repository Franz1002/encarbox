<?php

namespace App\Support;

use Livewire\Component;

/**
 * El check verde que se dibuja solo al terminar algo importante (3 de diciembre, a pedido de Franz): entregar un
 * paquete y registrar un recibo. Lo muestra public/js/efectos.js, encima de todo y por menos de un segundo, con una
 * vibración corta en el celular. Es un adorno: el aviso de siempre sigue diciendo lo que pasó.
 *
 * Si la pantalla se queda, va como evento del navegador en la misma respuesta. Si la pantalla se va a otra (registrar
 * vuelve a la lista; entregar desde el mapa vuelve al mapa), va en la sesión y lo muestra la página que se abre
 * (PwaServiceProvider, al final de la página).
 */
final class Exito
{
    public const SESION = 'eb_exito';

    public static function mostrar(Component $pantalla, string $texto, bool $seVa): void
    {
        if ($seVa) {
            session()->flash(self::SESION, $texto);

            return;
        }

        $pantalla->dispatch('eb-exito', texto: $texto);
    }

    /** Lo que dejó la pantalla de antes para la página que se abre, o null. Se saca de la sesión: sale una sola vez. */
    public static function pendiente(): ?string
    {
        $texto = session()->pull(self::SESION);

        return is_string($texto) && $texto !== '' ? $texto : null;
    }
}
