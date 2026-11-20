<?php

namespace App\Filament\Resources\PackageResource\Pages;

use App\Support\VistaPaquetes;

/** Paquetes que salieron con el repartidor y todavía no se entregaron. */
class PaquetesEnRuta extends ListPackages
{
    public const VISTA = VistaPaquetes::EN_RUTA;
}
