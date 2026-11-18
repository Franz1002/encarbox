<?php

namespace App\Filament\Resources\BitacoraResource\Pages;

use App\Filament\Resources\BitacoraResource;
use Filament\Resources\Pages\ListRecords;

class ListBitacora extends ListRecords
{
    protected static string $resource = BitacoraResource::class;

    public function getSubheading(): ?string
    {
        return 'Quién cambió qué: las cuentas, los paquetes editados o borrados, los pagos confirmados y los domicilios quitados, '
            . 'y los ajustes (la tarifa, el QR de cobro, los mapas y el tipo de cambio). Las contraseñas nunca se guardan. '
            . 'Nadie la puede cambiar ni borrar, y se guarda un año.';
    }
}
