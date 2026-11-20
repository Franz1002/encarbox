<?php

namespace App\Support;

/**
 * El primer nombre y el primer apellido de una persona, para una lista donde el nombre entero no entra (el recibo del
 * remitente con 4 o más paquetes; lo pidió Franz el 20 de noviembre): «Juan Rodríguez Pérez» → «Juan Rodríguez»,
 * «Juan Daniel Colque Ledezma» → «Juan Colque».
 *
 * Se cuenta desde el final, porque casi todos llevan dos apellidos: con tres partes o más, el primer apellido es la
 * penúltima. Con dos («Juan Rojas») o una, va como está. «de», «del», «la», «las», «los», «y» y «e» van con la palabra
 * que sigue, así «de la Cruz» es una sola parte: «José Luis de la Cruz Mamani» → «José de la Cruz», «María Mamani de
 * Quispe» → «María Mamani». Con tres partes no se puede saber si la segunda es otro nombre o un apellido («Ana María
 * Pérez» queda «Ana María»): el código y el celular igual dicen de quién es.
 */
class NombreYApellido
{
    /** Van pegadas a la palabra que sigue: son parte de un nombre o de un apellido compuesto. */
    private const PARTICULAS = ['de', 'del', 'la', 'las', 'los', 'y', 'e'];

    public static function de(?string $nombre): string
    {
        $partes = [];
        $pegadas = '';

        foreach (preg_split('/\s+/u', trim((string) $nombre), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $palabra) {
            if (in_array(mb_strtolower($palabra, 'UTF-8'), self::PARTICULAS, true)) {
                $pegadas .= $palabra . ' ';

                continue;
            }

            $partes[] = $pegadas . $palabra;
            $pegadas = '';
        }

        // Una «de» suelta al final (un nombre a medio escribir) va con lo anterior
        if ($pegadas !== '' && $partes !== []) {
            $partes[array_key_last($partes)] .= ' ' . rtrim($pegadas);
        } elseif ($pegadas !== '') {
            $partes[] = rtrim($pegadas);
        }

        $cuantas = count($partes);

        return $cuantas <= 2 ? implode(' ', $partes) : $partes[0] . ' ' . $partes[$cuantas - 2];
    }
}
