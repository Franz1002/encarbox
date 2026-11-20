<?php

namespace App\Filament\Resources\PackageResource\Pages;

use App\Support\VistaPaquetes;

/** Paquetes pendientes con entrega a domicilio que todavía no salieron. */
class PaquetesADomicilio extends ListPackages
{
    public const VISTA = VistaPaquetes::DOMICILIO;
}
