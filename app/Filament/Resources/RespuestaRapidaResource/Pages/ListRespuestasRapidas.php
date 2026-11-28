<?php

namespace App\Filament\Resources\RespuestaRapidaResource\Pages;

use App\Filament\Resources\RespuestaRapidaResource;
use App\Models\RespuestaRapida;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

/** La lista de respuestas rápidas, con «Nueva respuesta rápida» y «Editar» en una ventana (son dos campos). */
class ListRespuestasRapidas extends ListRecords
{
    protected static string $resource = RespuestaRapidaResource::class;

    protected ?string $subheading = 'Se usan en Conversaciones con el ⚡: el texto queda escrito en el campo para revisarlo y enviarlo.';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nueva respuesta rápida')
                ->modalWidth('lg')
                // Al final de la lista
                ->mutateFormDataUsing(fn (array $datos): array => $datos + ['orden' => (int) RespuestaRapida::max('orden') + 1]),
        ];
    }
}
