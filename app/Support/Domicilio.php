<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class Domicilio
{
    /** Días sin entregas (0 = domingo). */
    private const DIAS_SIN_ENTREGA = [CarbonInterface::SUNDAY];

    /** Las entregas a domicilio se hacen el siguiente día hábil (el sábado pasa al lunes). */
    public static function siguienteDiaHabil(?CarbonInterface $desde = null): Carbon
    {
        $dia = Carbon::instance($desde ?? now())->startOfDay()->addDay();

        while (in_array($dia->dayOfWeek, self::DIAS_SIN_ENTREGA, true)) {
            $dia->addDay();
        }

        return $dia;
    }

  
    /** "11 de noviembre" */
    public static function fechaLegible(CarbonInterface $fecha): string
    {
        return Carbon::instance($fecha)->locale('es')->isoFormat('D [de] MMMM');
    }
}