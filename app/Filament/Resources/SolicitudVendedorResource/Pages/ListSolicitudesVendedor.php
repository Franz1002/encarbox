<?php

namespace App\Filament\Resources\SolicitudVendedorResource\Pages;

use App\Filament\Resources\SolicitudVendedorResource;
use App\Services\SolicitudesVendedor;
use Filament\Resources\Pages\ListRecords;

class ListSolicitudesVendedor extends ListRecords
{
    protected static string $resource = SolicitudVendedorResource::class;

    protected static ?string $title = 'Solicitudes de vendedores';

    public function mount(): void
    {
        parent::mount();

        // Las rechazadas de hace más de 30 días se borran solas: tienen datos de alguien que no trabaja con nosotros
        SolicitudesVendedor::olvidarViejas();
    }

    public function getSubheading(): ?string
    {
        return 'Quienes pidieron ser vendedor desde el sitio. Verifícalos antes de aprobar: escríbeles o llámalos a ese celular y mira su página. Al aprobar se crea su enlace.';
    }
}
