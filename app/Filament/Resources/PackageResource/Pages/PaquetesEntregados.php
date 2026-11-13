<?php

namespace App\Filament\Resources\PackageResource\Pages;

use App\Support\VistaPaquetes;

/** Paquetes ya entregados, en la oficina o a domicilio. */
class PaquetesEntregados extends ListPackages
{
    public const VISTA = VistaPaquetes::ENTREGADOS;
}
