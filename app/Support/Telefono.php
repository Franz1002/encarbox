<?php

namespace App\Support;

use Closure;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

class Telefono
{
    // País que se asume cuando el número viene sin código (+...)
    public const REGION_POR_DEFECTO = 'BO';

    /**
     * Devuelve el número en formato E.164 (+59171234567) o null si no es válido.
     */
    public static function normalizar(?string $crudo): ?string
    {
        $crudo = trim((string) $crudo);

        if ($crudo === '') {
            return null;
        }

        $util = PhoneNumberUtil::getInstance();

        try {
            $numero = $util->parse($crudo, self::REGION_POR_DEFECTO);
        } catch (NumberParseException) {
            return null;
        }

        if (! $util->isValidNumber($numero)) {
            return null;
        }

        return $util->format($numero, PhoneNumberFormat::E164);
    }

    /**
     * El número como lo dice el personal: en Bolivia, los 8 dígitos sin el +591.
     * Un número de otro país se deja con su código.
     */
    public static function corto(?string $numero): string
    {
        $numero = trim((string) $numero);

        return preg_match('/^\+591(\d{8})$/', $numero, $partes) === 1 ? $partes[1] : $numero;
    }

    /**
     * Regla de validación reutilizable para los formularios de Filament.
     */
    public static function regla(): Closure
    {
        return fn () => function (string $attribute, $value, Closure $fail) {
            if (filled($value) && self::normalizar($value) === null) {
                $fail('Número inválido. Bolivia: 8 dígitos. Otro país: escribe + y el código de país.');
            }
        };
    }
}