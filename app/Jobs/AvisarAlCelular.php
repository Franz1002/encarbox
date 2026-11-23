<?php

namespace App\Jobs;

use App\Models\Package;
use App\Services\Avisos\AvisosCelular;
use App\Services\Avisos\AvisosPanel;
use App\Services\CobroDomicilio;
use App\Support\Horario;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/**
 * Un aviso al celular de quienes cobran (App\Services\Avisos\AvisosCelular): un domicilio por cobrar, un
 * comprobante, o el cobro a las 23 y a las 24 horas. Los del cobro se dejan en la cola al cobrar, para su hora; en
 * el hosting los atiende la tarea de cada minuto (cola-encarbox.sh), sin otra tarea programada.
 *
 * Al llegar su hora:
 * - el de las 24 horas pasa el cobro a "Pago vencido", aunque nadie abra el mapa (y aunque nadie tenga avisos);
 * - si ya no hace falta (pagó, le cobraron, se quitó el domicilio), no manda nada;
 * - con la oficina cerrada se deja otra vez en la cola, para la apertura ($alAbrir), y entonces vuelve a mirar.
 */
class AvisarAlCelular implements ShouldQueue
{
    use Queueable;

    /** Un intento: si un equipo no recibe, el error queda anotado en él (se ve en "Mi cuenta"). */
    public int $tries = 1;

    /**
     * @param  string  $tipo  uno de AvisosCelular::TIPOS
     * @param  ?string  $referencia  el cobro (cuándo vence) o el comprobante (cuándo llegó): si cambió, el aviso ya no vale
     * @param  string  $ocurrio  cuándo pasó lo que se avisa (para decirlo si llega tarde, al abrir)
     * @param  bool  $alAbrir  ya esperó la apertura de la oficina
     */
    public function __construct(
        public string $tipo,
        public int $paquete,
        public ?string $referencia,
        public string $ocurrio,
        public bool $alAbrir = false,
    ) {
    }

    public function handle(): void
    {
        $paquete = Package::find($this->paquete);

        if ($paquete === null) {
            return;
        }

        // A las 24 horas: "Pago vencido" ya, sin esperar a que alguien abra el mapa
        if ($this->tipo === 'vencido' && CobroDomicilio::vencer((int) $paquete->getKey()) > 0) {
            $paquete->refresh();
        }

        if (! AvisosCelular::sigueValiendo($this->tipo, $paquete, $this->referencia)) {
            return;
        }

        // La campana del panel, a su hora, también de noche (no suena si nadie tiene el sistema abierto): los del cobro
        // salen de aquí; los demás, en el momento, de AvisosCelular::avisar. Al volver a la cola para la apertura, ya está
        if (! $this->alAbrir && in_array($this->tipo, ['por_vencer', 'vencido'], true)) {
            AvisosPanel::avisar($this->tipo, $paquete, $this->referencia);
        }

        $equipos = AvisosCelular::equiposDeQuienesCobran($this->tipo);

        if ($equipos->isEmpty()) {
            return;
        }

        // Con la oficina cerrada no suena: vuelve a la cola para cuando abra. Una sola vez: si al volver sigue cerrada
        // (una cola que no espera, como la de las pruebas), se manda igual en vez de esperar sin fin
        $abre = Horario::apertura(now());

        if (! $this->alAbrir && $abre->gt(now())) {
            self::dispatch($this->tipo, $this->paquete, $this->referencia, $this->ocurrio, true)->delay($abre);

            return;
        }

        AvisosCelular::mandar(AvisosCelular::mensaje($this->tipo, $paquete, Carbon::parse($this->ocurrio), $this->alAbrir), $equipos);
    }
}
