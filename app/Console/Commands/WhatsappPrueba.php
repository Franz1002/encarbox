<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\CloudApi;
use Illuminate\Console\Command;
use Throwable;

class WhatsappPrueba extends Command
{
    protected $signature = 'whatsapp:prueba
        {telefono : Con código de país, ej. 59170000000}
        {--plantilla= : Nombre de una plantilla sin variables (si no se indica, envía texto)}
        {--idioma=en_US : Idioma de la plantilla}';

    protected $description = 'Envía un mensaje de prueba por la API de WhatsApp';

    public function handle(CloudApi $api): int
    {
        $telefono = $this->argument('telefono');

        try {
            $r = $this->option('plantilla')
                ? $api->enviarPlantilla($telefono, $this->option('plantilla'), $this->option('idioma'))
                : $api->enviarTexto($telefono, 'Prueba de conexión desde el sistema Encarbox.');

            $this->info('Enviado. ID del mensaje: ' . ($r['messages'][0]['id'] ?? '?'));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}