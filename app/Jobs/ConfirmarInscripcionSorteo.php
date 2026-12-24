<?php

namespace App\Jobs;

use App\Models\SorteoParticipante;
use App\Services\Sorteos;
use App\Services\WhatsApp\CloudApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * «Ya participa en el sorteo», a quien escribió antes y el personal sumó después (Sorteos::sumarLosDeHoy). En la cola: son
 * muchos de una vez. Una sola vez cada uno: un aviso repetido molesta más que uno que faltó.
 */
class ConfirmarInscripcionSorteo implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $participanteId)
    {
    }

    public function handle(CloudApi $api): void
    {
        $participante = SorteoParticipante::with('sorteo')->find($this->participanteId);

        // Lo quitaron o ya ganó (a ese le llega su propio mensaje)
        if ($participante !== null && $participante->gano_at === null) {
            Sorteos::responder($participante->sorteo, $participante->telefono, $participante->telefono,
                Sorteos::leDijimosQueNo($participante->telefono) ? 'ahora_si' : 'nuevo', $api);
        }
    }
}
