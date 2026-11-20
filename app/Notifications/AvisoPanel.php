<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Un aviso de la campana del panel (App\Services\Avisos\AvisosPanel). Se guarda en la base en el momento: a propósito
 * no va por la cola, como el de Filament (que sí), para que aparezca enseguida y no recién cuando pase la tarea de cada
 * minuto del hosting. $datos ya viene con la forma que entiende la campana de Filament ("format": "filament").
 */
class AvisoPanel extends Notification
{
    /** @param  array<string, mixed>  $datos */
    public function __construct(public array $datos)
    {
    }

    /** @return array<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return $this->datos;
    }
}
