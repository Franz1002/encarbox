<?php

namespace App\Support;

use App\Models\User;

/**
 * Lo que cada persona eligió la última vez al registrar: si el comprobante del remitente se imprime
 * en la oficina y si se le manda por WhatsApp. Se recuerda por persona porque depende de dónde
 * trabaja: en el mostrador casi siempre se imprime; quien recoge paquetes en la calle lo manda
 * por WhatsApp. Así nadie tiene que marcar lo mismo en cada registro.
 */
class OpcionesRegistro
{
    /** La primera vez: como en el mostrador. El remitente se lleva su ticket y no se paga el mensaje. */
    public const INICIAL = ['imprimir' => true, 'whatsapp' => false];

    /** @return array{imprimir: bool, whatsapp: bool} */
    public static function de(?User $usuario): array
    {
        $guardadas = is_array($usuario?->opciones_registro) ? $usuario->opciones_registro : [];

        return [
            'imprimir' => (bool) ($guardadas['imprimir'] ?? self::INICIAL['imprimir']),
            'whatsapp' => (bool) ($guardadas['whatsapp'] ?? self::INICIAL['whatsapp']),
        ];
    }

    /**
     * Guarda lo que se eligió. Solo llegan las casillas que estaban a la vista: una que no se
     * mostró (por ejemplo, con el WhatsApp apagado) conserva lo que tenía.
     *
     * @param  array{imprimir?: bool, whatsapp?: bool}  $elegidas
     */
    public static function recordar(?User $usuario, array $elegidas): void
    {
        if (! $usuario) {
            return;
        }

        $nuevas = array_merge(self::de($usuario), array_map('boolval', array_intersect_key($elegidas, self::INICIAL)));

        if ($nuevas === self::de($usuario) && is_array($usuario->opciones_registro)) {
            return;
        }

        // Sin eventos: es una preferencia de la persona sobre su propia cuenta, no un cambio de sus datos
        $usuario->forceFill(['opciones_registro' => $nuevas])->saveQuietly();
    }
}
