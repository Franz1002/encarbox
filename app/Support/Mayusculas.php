<?php

namespace App\Support;

/**
 * Las mayúsculas del registro (20 de noviembre, a pedido de Franz): el formulario las corrige solo, al salir del campo
 * y al guardar, para no tener que escribirlo de nuevo.
 *
 * - El nombre del destinatario, con mayúscula al empezar cada nombre y «de», «del», «la», «las», «los», «y», «e» en
 *   minúscula: «maría de los ángeles pérez» o «MARÍA DE LOS ÁNGELES PÉREZ» → «María de los Ángeles Pérez». Lo que se
 *   escribió a propósito con una mayúscula en medio (McDonald) no se toca, ni una sigla corta en un nombre escrito con
 *   mayúsculas y minúsculas (Farmacia Chávez SRL).
 * - La descripción, con mayúscula solo al empezar y al empezar cada parte después de «;» (cada parte es el talón de un
 *   bulto): «camisa;libro» → «Camisa; Libro». Lo demás queda como se escribió («celular Samsung»), salvo si todo se
 *   escribió en mayúsculas: «CELULAR; CAJA DE ZAPATOS» → «Celular; Caja de zapatos».
 */
class Mayusculas
{
    /** Van en minúscula dentro de un nombre (no al empezarlo). */
    private const PARTICULAS = ['de', 'del', 'la', 'las', 'los', 'y', 'e'];

    /** Una palabra en mayúsculas de hasta tantas letras, en un nombre escrito con mayúsculas y minúsculas, es una sigla. */
    private const LETRAS_SIGLA = 4;

    public static function nombre(?string $texto): ?string
    {
        if ($texto === null) {
            return null;
        }

        $palabras = preg_split('/\s+/u', trim($texto), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // Escrito todo en minúsculas o todo en mayúsculas (con el bloqueo de mayúsculas): se arregla cada palabra. Si
        // no, lo que ya tiene mayúsculas y minúsculas puede ser a propósito
        $parejo = ! preg_match('/\p{Ll}/u', $texto) || ! preg_match('/\p{Lu}/u', $texto);

        foreach ($palabras as $i => $palabra) {
            $minuscula = mb_strtolower($palabra, 'UTF-8');

            if ($i > 0 && in_array($minuscula, self::PARTICULAS, true)) {
                $palabras[$i] = $minuscula;
            } elseif (! $parejo && self::esSigla($palabra)) {
                $palabras[$i] = $palabra;
            } elseif (! $parejo && self::mayusculaEnMedio($palabra)) {
                $palabras[$i] = self::primeraMayuscula($palabra);
            } else {
                // Cada parte de un nombre compuesto: «ana-maría» → «Ana-María»
                $palabras[$i] = implode('-', array_map(self::primeraMayuscula(...), explode('-', $minuscula)));
            }
        }

        return implode(' ', $palabras);
    }

    public static function descripcion(?string $texto): ?string
    {
        if ($texto === null) {
            return null;
        }

        $todoMayusculas = ! preg_match('/\p{Ll}/u', $texto) && preg_match('/\p{Lu}/u', $texto);
        $partes = [];

        foreach (explode(';', $texto) as $parte) {
            $parte = trim(preg_replace('/\s+/u', ' ', $parte) ?? $parte);

            if ($parte === '') {
                continue;
            }

            $partes[] = self::primeraMayuscula($todoMayusculas ? mb_strtolower($parte, 'UTF-8') : $parte);
        }

        return implode('; ', $partes);
    }

    /** La primera letra en mayúscula, aunque vaya después de un signo («¿frágil?» → «¿Frágil?»); no si empieza con un número. */
    private static function primeraMayuscula(string $texto): string
    {
        return preg_replace_callback(
            '/^([^\p{L}\p{N}]*)(\p{L})/u',
            fn (array $m): string => $m[1] . mb_strtoupper($m[2], 'UTF-8'),
            $texto,
            1,
        ) ?? $texto;
    }

    private static function esSigla(string $palabra): bool
    {
        $letras = preg_replace('/[^\p{L}]/u', '', $palabra) ?? '';
        $largo = mb_strlen($letras, 'UTF-8');

        return $largo >= 2 && $largo <= self::LETRAS_SIGLA && ! preg_match('/\p{Ll}/u', $letras);
    }

    /** «McDonald»: una mayúscula después de la primera letra, y alguna minúscula. */
    private static function mayusculaEnMedio(string $palabra): bool
    {
        return (bool) preg_match('/\p{L}.*\p{Lu}/u', $palabra) && (bool) preg_match('/\p{Ll}/u', $palabra);
    }
}
