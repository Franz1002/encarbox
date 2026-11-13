<?php

namespace App\Filament\Resources\PackageResource\Pages;

use App\Support\VistaPaquetes;

/** Paquetes pendientes que el destinatario retira en la oficina. */
class PaquetesEnOficina extends ListPackages
{
    public const VISTA = VistaPaquetes::OFICINA;
}
