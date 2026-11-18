<?php

namespace App\Support;

/**
 * El equipo desde el que se entra, dicho en corto: "Chrome en Android", "Safari en iPhone". Para el registro
 * de accesos. Es lo que el navegador dice de sí mismo: sirve para mirar, no como prueba.
 */
final class Navegador
{
    public static function resumen(?string $agente): string
    {
        $agente = (string) $agente;

        if (trim($agente) === '') {
            return 'Desconocido';
        }

        $sistema = match (true) {
            str_contains($agente, 'iPhone') => 'iPhone',
            str_contains($agente, 'iPad') => 'iPad',
            str_contains($agente, 'Android') => 'Android',
            str_contains($agente, 'Windows') => 'Windows',
            str_contains($agente, 'CrOS') => 'Chromebook',
            str_contains($agente, 'Macintosh') || str_contains($agente, 'Mac OS X') => 'Mac',
            str_contains($agente, 'Linux') => 'Linux',
            default => null,
        };

        // El orden importa: Edge, Opera y Samsung Internet también dicen "Chrome", y Chrome también dice "Safari"
        $navegador = match (true) {
            (bool) preg_match('/\b(Edg|EdgA|EdgiOS)\//', $agente) => 'Edge',
            (bool) preg_match('/\b(OPR|Opera)\b/', $agente) => 'Opera',
            str_contains($agente, 'SamsungBrowser/') => 'Samsung Internet',
            (bool) preg_match('/\b(Firefox|FxiOS)\//', $agente) => 'Firefox',
            (bool) preg_match('/\b(Chrome|CriOS|HeadlessChrome)\//', $agente) => 'Chrome',
            str_contains($agente, 'Safari/') => 'Safari',
            (bool) preg_match('/curl|wget|python|Go-http|okhttp|java|bot|spider/i', $agente) => 'Un programa, no un navegador',
            default => 'Otro navegador',
        };

        return $sistema !== null ? $navegador . ' en ' . $sistema : $navegador;
    }
}
