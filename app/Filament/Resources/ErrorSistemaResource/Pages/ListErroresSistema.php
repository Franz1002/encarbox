<?php

namespace App\Filament\Resources\ErrorSistemaResource\Pages;

use App\Filament\Resources\ErrorSistemaResource;
use Filament\Resources\Pages\ListRecords;

class ListErroresSistema extends ListRecords
{
    protected static string $resource = ErrorSistemaResource::class;

    public function getSubheading(): ?string
    {
        return 'Lo que falló en el sistema, uno por tipo de error, con cuántas veces pasó. Sin datos de clientes: los números largos y los correos van tapados. '
            . 'Si no sabes qué hacer con uno, pásaselo a Claude con su mensaje y dónde pasó.';
    }
}
