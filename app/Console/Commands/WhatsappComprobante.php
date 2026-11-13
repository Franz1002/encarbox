<?php

namespace App\Console\Commands;

use App\Models\Package;
use App\Services\ComprobanteRemitente;
use App\Services\WhatsApp\AvisosWhatsapp;
use Illuminate\Console\Command;
use Throwable;

class WhatsappComprobante extends Command
{
    protected $signature = 'whatsapp:comprobante
        {paquete : ID o código de cualquier paquete del recibo}
        {--a= : Enviar a otro celular (para pruebas), ej. 59170000000}';

    protected $description = 'Envía al remitente, por WhatsApp, el comprobante de su recibo (PDF con todos sus paquetes)';

    public function handle(AvisosWhatsapp $avisos): int
    {
        $valor = $this->argument('paquete');

        $paquete = Package::where('codigo', $valor)
            ->when(ctype_digit($valor), fn($q) => $q->orWhere('id', (int) $valor))
            ->first();

        if (! $paquete) {
            $this->error("No existe el paquete {$valor}.");

            return self::FAILURE;
        }

        try {
            $respuesta = $avisos->comprobanteAlRemitente($paquete, $this->option('a'));

            $this->info(sprintf(
                'Enviado el recibo %s (%s). ID del mensaje: %s',
                ComprobanteRemitente::numero($paquete),
                ComprobanteRemitente::cantidad(ComprobanteRemitente::paquetes($paquete)->count()),
                $respuesta['messages'][0]['id'] ?? 'sin ID',
            ));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
