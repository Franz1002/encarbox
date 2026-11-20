<?php

namespace App\Support;

use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;

/**
 * Por qué un mensaje de WhatsApp no le llegó a alguien, con palabras para el personal.
 * El error de Meta tal cual queda en el mensaje guardado (whatsapp_mensajes.error): en pantalla
 * no se muestra, porque está en inglés y a veces trae direcciones de la cuenta.
 */
class MotivoWhatsapp
{
    /**
     * $fallido es el mensaje que Meta rechazó, o null si el sistema nunca llegó a enviarlo.
     * $quien: "El remitente" o "El destinatario".
     */
    public static function deNoLlegar(?string $telefono, ?WhatsappMensaje $fallido, string $quien): string
    {
        if (WhatsappBaja::estaDeBaja($telefono)) {
            return "{$quien} pidió no recibir mensajes por este WhatsApp.";
        }

        if (! $fallido) {
            return 'El sistema no llegó a enviarlo.';
        }

        $error = mb_strtolower((string) $fallido->error);

        return match (true) {
            str_contains($error, 'payment') => 'Meta no lo envió por un problema con el pago de la cuenta de WhatsApp.',
            str_contains($error, 'undeliverable'),
            str_contains($error, 'not a valid whatsapp'),
            str_contains($error, 'incapable') => 'Ese celular no tiene WhatsApp o no puede recibir el mensaje. Revisa el número.',
            str_contains($error, 'access token') => 'WhatsApp rechazó la clave de acceso del sistema.',
            str_contains($error, 'template') => 'Meta no aceptó la plantilla del mensaje.',
            default => 'WhatsApp no pudo entregarlo.',
        };
    }
}
