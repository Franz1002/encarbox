<?php

namespace App\Jobs;

use App\Models\Vendedor;
use App\Services\Avisos\AvisosVendedor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Un aviso al celular de un vendedor (App\Services\Avisos\AvisosVendedor): recibimos sus paquetes, se entregó uno, no
 * encontramos al destinatario o su recojo está confirmado. En el hosting lo manda la tarea de cada minuto
 * (cola-encarbox.sh): llega hasta un minuto después. Al salir arma el aviso con lo de ese momento y, si ya no vale (el
 * paquete se borró, el recojo se canceló), no manda nada. Al momento, también de noche: lo eligió Franz.
 */
class AvisarAlVendedor implements ShouldQueue
{
    use Queueable;

    /** Un intento: si un celular no recibe, el error queda anotado en él. */
    public int $tries = 1;

    /**
     * @param  string  $tipo  una de las claves de AvisosVendedor::TIPOS
     * @param  int  $sujeto  el paquete (o el primero del recibo) o el recojo
     */
    public function __construct(
        public string $tipo,
        public int $vendedor,
        public int $sujeto,
    ) {
    }

    public function handle(): void
    {
        $vendedor = Vendedor::query()->find($this->vendedor);

        if ($vendedor === null) {
            return;
        }

        $aviso = AvisosVendedor::mensaje($this->tipo, $vendedor, $this->sujeto);

        if ($aviso !== null) {
            AvisosVendedor::mandar($this->tipo, $vendedor, $aviso);
        }
    }
}
