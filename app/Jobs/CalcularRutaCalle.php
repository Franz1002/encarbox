<?php

namespace App\Jobs;

use App\Services\RutaPorCalle;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Calcula y guarda la distancia por calle hasta la ubicación de un domicilio apenas llega (la manda
 * el cliente por WhatsApp o la marca el personal en el mapa). Así, cuando alguien abre Cobrar, el precio
 * por calle ya está y la ventana no espera al servicio. Va por la cola para no demorar la respuesta.
 */
class CalcularRutaCalle implements ShouldQueue
{
    use Queueable;

    /** Un segundo intento a los 5 minutos, por si el servicio estaba caído. */
    public int $tries = 2;

    public function __construct(public float $lat, public float $lng)
    {
    }

    public function handle(): void
    {
        if (RutaPorCalle::calcular($this->lat, $this->lng) === null && RutaPorCalle::activa() && $this->attempts() < $this->tries) {
            $this->release(300);
        }
    }
}
