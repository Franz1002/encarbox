<?php

namespace App\Console\Commands;

use App\Models\Package;
use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\AvisosWhatsapp;
use Illuminate\Console\Command;
use Throwable;

class WhatsappAviso extends Command
{
    protected $signature = 'whatsapp:aviso
        {paquete : ID o código del paquete}
        {--a= : Enviar a otro celular (para pruebas), ej. 59170000000}';

    protected $description = 'Envía al destinatario el aviso de paquete por WhatsApp';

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
            $avisos->avisarDestinatario($paquete, $this->option('a'));

            $ultimo = WhatsappMensaje::where('package_id', $paquete->id)->latest('id')->first();
            $this->info("Enviado con la plantilla {$ultimo?->plantilla} ({$ultimo?->wamid}).");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}