<?php

namespace App\Console\Commands;

use App\Models\Package;
use App\Services\TicketTermico;
use Illuminate\Console\Command;

class ImprimirRecibo extends Command
{
    protected $signature = 'ticket:recibo {lote? : Número de recibo, por ejemplo R-00123} {--sin-talones : Imprime solo el ticket del remitente}';

    protected $description = 'Imprime el ticket del remitente y los talones de un recibo (por defecto, el último)';

    public function handle(): int
    {
        $lote = $this->argument('lote');

        $paquete = $lote
            ? Package::where('lote', $lote)->first()
            : Package::latest('id')->first();

        if (! $paquete) {
            $this->error('No se encontró ningún paquete para ese recibo.');

            return self::FAILURE;
        }

        try {
            TicketTermico::imprimir(
                TicketTermico::paquetesDelRecibo($paquete),
                ! $this->option('sin-talones')
            );

            $this->info('Listo: revisa el papel.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('No se pudo imprimir: ' . $e->getMessage());

            return self::FAILURE;
        }
    }
}