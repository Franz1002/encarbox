<?php

namespace App\Jobs;

use App\Models\WhatsappMensaje;
use App\Services\Avisos\AvisosCelular;
use App\Support\Horario;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/**
 * El aviso al celular de un mensaje de un cliente que el sistema no atiende solo (App\Services\Avisos\AvisosCelular,
 * desde el 30 de noviembre). Se deja en la cola al llegar el mensaje; en el hosting lo atiende la tarea de cada minuto.
 *
 * Al correr:
 * - si el cliente ya mandó otro mensaje después, no manda nada: lo avisa el trabajo de ese otro (así, varios
 *   mensajes seguidos son un solo aviso, con la cuenta);
 * - si alguien ya leyó la conversación, tampoco;
 * - con la oficina cerrada se deja otra vez en la cola, para la apertura ($alAbrir), y entonces vuelve a mirar.
 */
class AvisarMensajeAlCelular implements ShouldQueue
{
    use Queueable;

    /** Un intento: si un equipo no recibe, el error queda anotado en él (se ve en "Mi cuenta"). */
    public int $tries = 1;

    /**
     * @param  string  $telefono  el del cliente, solo con dígitos (591…), como en whatsapp_mensajes
     * @param  int  $mensaje  el mensaje que lo pidió (whatsapp_mensajes.id)
     * @param  bool  $alAbrir  ya esperó la apertura de la oficina
     */
    public function __construct(
        public string $telefono,
        public int $mensaje,
        public bool $alAbrir = false,
    ) {
    }

    public function handle(): void
    {
        $mensaje = WhatsappMensaje::find($this->mensaje);

        if ($mensaje === null || ! AvisosCelular::mensajeSigueValiendo($this->telefono, $mensaje)) {
            return;
        }

        $equipos = AvisosCelular::equiposDeQuienesCobran(AvisosCelular::MENSAJE);

        if ($equipos->isEmpty()) {
            return;
        }

        // Con la oficina cerrada no suena: vuelve a la cola para cuando abra. Una sola vez: si al volver sigue cerrada
        // (una cola que no espera, como la de las pruebas), se manda igual en vez de esperar sin fin
        $abre = Horario::apertura(now());

        if (! $this->alAbrir && $abre->gt(now())) {
            self::dispatch($this->telefono, $this->mensaje, true)->delay($abre);

            return;
        }

        AvisosCelular::mandar(AvisosCelular::deMensaje($this->telefono, $mensaje, $this->alAbrir), $equipos);
    }
}
