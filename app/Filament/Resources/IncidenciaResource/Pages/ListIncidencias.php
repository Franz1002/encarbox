<?php

namespace App\Filament\Resources\IncidenciaResource\Pages;

use App\Filament\Resources\IncidenciaResource;
use App\Support\Permisos;
use Filament\Resources\Pages\ListRecords;

class ListIncidencias extends ListRecords
{
    protected static string $resource = IncidenciaResource::class;

    public function getSubheading(): ?string
    {
        return 'Los problemas con un paquete, las abiertas primero. Se anotan desde el paquete (en Paquetes, en el Mapa de domicilios o en Mi ruta) y quedan abiertas hasta que '
            . (Permisos::puede(Permisos::RESOLVER_INCIDENCIAS) ? 'escribes cómo se resolvió, con «Resolver».' : 'un administrador escribe cómo se resolvió.');
    }
}
