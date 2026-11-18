<?php

namespace App\Filament\Resources\AccesoResource\Pages;

use App\Filament\Resources\AccesoResource;
use App\Models\Acceso;
use Filament\Resources\Pages\ListRecords;

class ListAccesos extends ListRecords
{
    protected static string $resource = AccesoResource::class;

    public function getSubheading(): ?string
    {
        return 'Cada inicio de sesión, bien o mal, con la conexión y el equipo. Lo sospechoso va en rojo y con un triángulo: una cuenta bloqueada, '
            . Acceso::FALLOS_SOSPECHOSOS . ' o más intentos fallidos seguidos desde una misma conexión en una hora, y una entrada después de '
            . Acceso::FALLOS_ANTES_DE_ENTRAR . ' o más intentos fallidos con esa cuenta. Se guarda un año.';
    }
}
