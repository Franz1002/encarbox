<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Mike42\Escpos\CapabilityProfile;
use Mike42\Escpos\PrintConnectors\WindowsPrintConnector;
use Mike42\Escpos\Printer;

class ImprimirPrueba extends Command
{
    protected $signature = 'ticket:prueba';

    protected $description = 'Imprime un ticket de prueba en la impresora de tickets';

    public function handle(): int
    {
        $printer = null;

        try {
            $connector = new WindowsPrintConnector(config('encarbox.impresora_tickets'));
            $printer = new Printer($connector, CapabilityProfile::load('default'));

            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->setEmphasis(true);
            $printer->text("E N C A R B O X\n");
            $printer->setEmphasis(false);
            $printer->text("Prueba de impresion\n");
            $printer->text("------------------------------------------------\n");

            $printer->setJustification(Printer::JUSTIFY_LEFT);
            $printer->text("Tildes: á é í ó ú ñ Ñ ¿ ¡\n");
            $printer->text("Monto: Bs. 12.50\n");
            $printer->text("Destinatario: Rosa Quispe\n");
            $printer->text("------------------------------------------------\n");

            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->text("CODIGO DE RETIRO\n");
            $printer->setTextSize(2, 2);
            $printer->text("ENB-7K4M2X\n");
            $printer->setTextSize(1, 1);
            $printer->qrCode('ENB-7K4M2X', Printer::QR_ECLEVEL_M, 6);

            $printer->feed(3);
            $printer->cut();

            $this->info('Listo: revisa el papel.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('No se pudo imprimir: ' . $e->getMessage());

            return self::FAILURE;
        } finally {
            if ($printer) {
                $printer->close();
            }
        }
    }
}