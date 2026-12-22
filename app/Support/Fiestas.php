<?php

namespace App\Support;

/**
 * Los adornos de Navidad y Año Nuevo del sitio público (22 de diciembre, a pedido de Franz).
 *
 * Las fechas y los saludos están en config/encarbox.php ('fiestas'), en hora de Bolivia: se encienden, cambian y se
 * apagan solos, sin volver a actualizar el hosting. Lo que se ve está en public/css/fiestas.css y public/js/fiestas.js.
 */
class Fiestas
{
    /**
     * La fiesta de hoy ('navidad' o 'ano-nuevo'), o null.
     *
     * Con ?fiesta=ano-nuevo en la dirección se puede mirar la otra antes de su fecha, y solo hasta que pase la última:
     * después, un enlace viejo no vuelve a encender nada.
     */
    public static function hoy(?string $mirar = null): ?string
    {
        $fiestas = (array) config('encarbox.fiestas', []);
        $dia = now(config('app.timezone'))->toDateString();

        if ($fiestas === [] || $dia > max(array_column($fiestas, 'hasta'))) {
            return null;
        }

        if ($mirar !== null && isset($fiestas[$mirar])) {
            return $mirar;
        }

        foreach ($fiestas as $clave => $f) {
            if ($dia >= $f['desde'] && $dia <= $f['hasta']) {
                return $clave;
            }
        }

        return null;
    }

    /** «Felices fiestas te desea Encarbox»; de «usted» en las páginas que hablan así (el seguimiento y la de una vendedora). */
    public static function saludo(string $fiesta, bool $deUsted = false): string
    {
        $f = (array) config("encarbox.fiestas.{$fiesta}", []);

        return (string) ($deUsted ? ($f['saludo_usted'] ?? $f['saludo'] ?? '') : ($f['saludo'] ?? ''));
    }
}
