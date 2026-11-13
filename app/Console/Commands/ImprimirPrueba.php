<?php

namespace App\Console\Commands;

use App\Services\ColaImpresion;
use App\Services\TicketTermico;
use Illuminate\Console\Command;

class ImprimirPrueba extends Command
{
    protected $signature = 'ticket:prueba';

    protected $description = 'Imprime un ticket de prueba en la impresora de tickets';

    public function handle(): int
    {
        try {
            TicketTermico::imprimirPrueba();
        } catch (\Throwable $e) {
            $this->error('No se pudo imprimir: ' . $e->getMessage());

            return self::FAILURE;
        }

        if (! ColaImpresion::activa()) {
            $this->info('Listo: revisa el papel.');

            return self::SUCCESS;
        }

        // En el hosting el ticket no sale de aquí: lo imprime la PC de la oficina
        $this->info('El ticket de prueba quedó en espera.');
        $this->line(ColaImpresion::oficinaConectada()
            ? 'La PC de la oficina está conectada: tiene que salir en unos segundos.'
            : 'La PC de la oficina no está conectada. Sale cuando ahí corra "php artisan impresion:atender".');

        return self::SUCCESS;
    }
}
