<?php

namespace App\Services;

use App\Support\Domicilio;
use Illuminate\Support\Carbon;

/**
 * Desde cuántos pedidos se recogen sin costo: 10, o menos mientras dure una promoción. Hoy no hay ninguna: la de Navidad
 * (desde 5) se puso y la quitó Franz el 22 de diciembre. Los números y el último día están en config/encarbox.php
 * ('sitio.recojo_gratis_desde' y 'sitio.recojo_promocion'); pasado ese día vuelve sola a la de siempre, en el sitio, la
 * app de las vendedoras y la tablet del mostrador.
 */
final class RecojoGratis
{
    public static function desde(): int
    {
        return self::promocion()['desde'] ?? self::deSiempre();
    }

    /** «Por Navidad, hasta el 31 de diciembre. Después, desde 10.», o null sin promoción. */
    public static function aclaracion(): ?string
    {
        $promocion = self::promocion();

        return $promocion === null ? null
            : $promocion['motivo'] . ', hasta el ' . Domicilio::fechaLegible(Carbon::parse($promocion['hasta'])) . '. Después, desde ' . self::deSiempre() . '.';
    }

    private static function deSiempre(): int
    {
        return (int) config('encarbox.sitio.recojo_gratis_desde', 10);
    }

    /** @return array{desde: int, hasta: string, motivo: string}|null la de hoy (en hora de Bolivia, el último día incluido) */
    private static function promocion(): ?array
    {
        $promocion = config('encarbox.sitio.recojo_promocion');

        return is_array($promocion) && now(config('app.timezone'))->toDateString() <= $promocion['hasta'] ? $promocion : null;
    }
}
