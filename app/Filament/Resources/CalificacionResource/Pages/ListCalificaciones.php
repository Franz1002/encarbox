<?php

namespace App\Filament\Resources\CalificacionResource\Pages;

use App\Filament\Resources\CalificacionResource;
use App\Models\Calificacion;
use Filament\Resources\Pages\ListRecords;

class ListCalificaciones extends ListRecords
{
    protected static string $resource = CalificacionResource::class;

    public function getSubheading(): ?string
    {
        $total = Calificacion::query()->count();

        if ($total === 0) {
            return 'Lo que calificaron los clientes en el seguimiento de su paquete entregado.';
        }

        $promedio = number_format((float) Calificacion::query()->avg('estrellas'), 1, ',', '');
        $ultimos = Calificacion::query()->where('created_at', '>=', now()->subDays(30));
        $mes = (clone $ultimos)->count();

        return "Promedio: {$promedio} de 5, con {$total} " . ($total === 1 ? 'calificación' : 'calificaciones')
            . ($mes > 0 ? ' (en los últimos 30 días, ' . number_format((float) $ultimos->avg('estrellas'), 1, ',', '') . " con {$mes})" : '')
            . '. Con 1 o 2 estrellas llega un aviso a la campana; con 4 o 5 se le ofrece al cliente la reseña en Google.';
    }
}
