<?php

namespace App\Filament\Resources\VendedorResource\Pages;

use App\Filament\Resources\VendedorResource;
use App\Services\EnlaceVendedor;
use Filament\Resources\Pages\ListRecords;

class ListVendedores extends ListRecords
{
    protected static string $resource = VendedorResource::class;

    public function getSubheading(): ?string
    {
        return 'Cada remitente, por su celular, con su enlace privado: ahí ve cómo van sus paquetes de los últimos '
            . EnlaceVendedor::DIAS . ' días, sin montos ni celulares, y su resumen por mes. Se anotan solos al registrar sus paquetes.';
    }
}
