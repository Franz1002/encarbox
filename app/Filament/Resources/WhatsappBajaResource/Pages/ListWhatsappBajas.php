<?php

namespace App\Filament\Resources\WhatsappBajaResource\Pages;

use App\Filament\Resources\WhatsappBajaResource;
use Filament\Resources\Pages\ListRecords;

class ListWhatsappBajas extends ListRecords
{
    protected static string $resource = WhatsappBajaResource::class;

    public function getSubheading(): ?string
    {
        return 'Tocaron «No deseo avisos» y el sistema ya no les escribe. Quítalo solo si tiene otro paquete o lo tocó por error: alguien que no quiere mensajes puede bloquear el número.';
    }
}
