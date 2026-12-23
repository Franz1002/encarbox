<?php

namespace App\Console\Commands;

use App\Models\Package;
use App\Services\TicketImagen;
use App\Services\WhatsApp\CloudApi;
use App\Services\WhatsApp\PlantillasNuevas;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Crea en Meta las plantillas nuevas del aviso (App\Services\WhatsApp\PlantillasNuevas) y las manda a revisión: la del PDF
 * y la de solo texto (28 de noviembre) y, desde el 4 de diciembre, la del ticket como imagen. Se corre
 * en el hosting, una vez: usa la clave de WhatsApp de ahí sin mostrarla. Desde el 9 de diciembre, también la del pedido de
 * la tienda a domicilio (PlantillasNuevas::AVISO_DOMICILIO) y, desde el 21 de diciembre, las de cada sucursal
 * (PlantillasNuevas::DE_SUCURSAL: la dirección, el horario y el celular de consultas como variables). Lo pidió Franz el 28 de noviembre, para que Meta
 * las revise durante el fin de semana. No cambia nada de lo que se envía: hasta que Meta las apruebe y el sistema pase a
 * usarlas, siguen saliendo las de antes.
 *
 * Una plantilla que ya existe no se vuelve a crear. Con --solo-mostrar dice qué crearía, sin crear nada.
 */
class WhatsappCrearPlantillas extends Command
{
    protected $signature = 'whatsapp:crear-plantillas
        {--app= : El id de la app de Meta, si no se encuentra solo (developers.facebook.com, arriba en el panel de la app)}
        {--solo-mostrar : Muestra el texto y lo que crearía, sin crear nada}';

    protected $description = 'Crea en Meta las plantillas nuevas del aviso al destinatario y las manda a revisión';

    public function handle(CloudApi $api): int
    {
        // Las de cada sucursal, las últimas que se sumaron (las demás ya están aprobadas): la del aviso con la imagen y la
        // del domicilio de la tienda (la de solo texto es como la de la imagen, sin el QR)
        foreach ([
            PlantillasNuevas::AVISO_IMAGEN_SUCURSAL => ['[imagen del ticket]', PlantillasNuevas::BOTONES],
            PlantillasNuevas::AVISO_DOMICILIO_SUCURSAL => [PlantillasNuevas::ENCABEZADO_DOMICILIO, PlantillasNuevas::BOTONES_DOMICILIO_SUCURSAL],
        ] as $nombre => [$encabezado, $botones]) {
            $this->line('El texto de ' . $nombre . ', como le llegaría a un cliente de Cochabamba:');
            $this->newLine();
            $this->line($encabezado);
            $this->line(PlantillasNuevas::textoDeEjemplo($nombre));
            $this->newLine();
            $this->line(PlantillasNuevas::PIE_SUCURSAL);
            $this->line('Botones: ' . implode(' · ', $botones));
            $this->newLine();
        }

        if (blank(config('services.whatsapp.token')) || blank(config('services.whatsapp.waba_id'))) {
            $this->error('Faltan las claves de WhatsApp en este sistema (el token o el id de la cuenta): se corre en el hosting.');

            return self::FAILURE;
        }

        // Las que ya existen, para no crearlas dos veces
        try {
            $existentes = collect($api->plantillasDeMeta())->pluck('status', 'name');
        } catch (Throwable $e) {
            $this->error('No se pudo preguntar a Meta qué plantillas hay: ' . $e->getMessage());

            return self::FAILURE;
        }

        $faltan = collect(PlantillasNuevas::TODAS)
            ->reject(function (string $nombre) use ($existentes): bool {
                if ($existentes->has($nombre)) {
                    $this->line("{$nombre}: ya existe en Meta (estado {$existentes[$nombre]}): no se vuelve a crear.");

                    return true;
                }

                return false;
            })
            ->values();

        if ($faltan->isEmpty()) {
            $this->info('No hay nada que crear.');

            return self::SUCCESS;
        }

        if ($this->option('solo-mostrar')) {
            $this->info('Crearía: ' . $faltan->implode(', ') . '. No se creó nada (--solo-mostrar).');

            return self::SUCCESS;
        }

        $pidio = $faltan;

        // El ticket de ejemplo para el encabezado de la que lleva el PDF: un paquete inventado, que no se guarda
        $ejemplo = null;

        if ($faltan->contains(PlantillasNuevas::AVISO_PDF)) {
            try {
                $ejemplo = $api->subirEjemploDePlantilla($this->ticketDeEjemplo(), 'Encarbox-ENB-K3A7UV.pdf', 'application/pdf', $this->option('app'));
            } catch (Throwable $e) {
                $this->error('No se pudo subir el PDF de ejemplo: ' . $e->getMessage());
                $faltan = $faltan->reject(fn (string $n): bool => $n === PlantillasNuevas::AVISO_PDF)->values();
            }
        }

        // La imagen del ticket de ejemplo, para las que la llevan arriba (4 y 21 de diciembre): una sola subida para las dos
        $conImagen = [PlantillasNuevas::AVISO_IMAGEN, PlantillasNuevas::AVISO_IMAGEN_SUCURSAL];
        $ejemploImagen = null;

        if ($faltan->intersect($conImagen)->isNotEmpty()) {
            try {
                $ejemploImagen = $api->subirEjemploDePlantilla(TicketImagen::png($this->paqueteDeEjemplo(), conFiestas: false), 'Encarbox-ENB-K3A7UV.png', 'image/png', $this->option('app'));
            } catch (Throwable $e) {
                $this->error('No se pudo subir la imagen de ejemplo: ' . $e->getMessage());
                $faltan = $faltan->reject(fn (string $n): bool => in_array($n, $conImagen, true))->values();
            }
        }

        $definiciones = PlantillasNuevas::definiciones($ejemplo, $ejemploImagen);
        $bien = true;

        foreach ($faltan as $nombre) {
            try {
                $r = $api->crearPlantilla($definiciones[$nombre]);
                $this->info("{$nombre}: enviada a revisión de Meta (estado " . ($r['status'] ?? '?') . ').');
            } catch (Throwable $e) {
                $bien = false;
                $this->error("{$nombre}: Meta no la aceptó. " . $e->getMessage());
            }
        }

        // Si un ejemplo no subió, su plantilla no se creó: el comando termina mal, para volver a correrlo
        $sinEjemplo = $ejemplo === null && $pidio->contains(PlantillasNuevas::AVISO_PDF)
            || $ejemploImagen === null && $pidio->intersect($conImagen)->isNotEmpty();

        return $bien && ! $sinEjemplo ? self::SUCCESS : self::FAILURE;
    }

    /** El PDF del ticket de un paquete inventado (no se guarda en la base). */
    private function ticketDeEjemplo(): string
    {
        return $this->paqueteDeEjemplo()->generarTicketPdf()->output();
    }

    /** Un paquete inventado, que no se guarda en la base. */
    private function paqueteDeEjemplo(): Package
    {
        $paquete = new Package([
            'remitente_nombre' => 'Tienda Sol',
            'remitente_telefono' => '+59170000000',
            'destinatario_nombre' => 'María Fernández',
            'destinatario_telefono' => '+59170000001',
            'descripcion' => 'Caja de zapatos',
            'costo_almacenaje' => 3,
        ]);
        $paquete->forceFill(['codigo' => 'ENB-K3A7UV', 'id' => 1001, 'ubicacion' => 'B4', 'estado' => 'pendiente']);
        $paquete->created_at = Carbon::now();
        $paquete->updated_at = Carbon::now();

        return $paquete;
    }
}
