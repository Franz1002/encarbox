<?php

namespace App\Support;

/**
 * Más tiempo para un pedido de la página que hace varias llamadas a WhatsApp. En la consola no hay tope, y
 * set_time_limit() se lo pondría a todo el proceso: cortaría la cola o la corrida de las pruebas (pasó en GitHub el 2 y el
 * 21 de diciembre). Por eso solo se sube uno que ya existe y es menor.
 */
final class TiempoLimite
{
    public static function alMenos(int $segundos): void
    {
        $tope = (int) ini_get('max_execution_time');

        if ($tope > 0 && $tope < $segundos) {
            @set_time_limit($segundos);
        }
    }
}
