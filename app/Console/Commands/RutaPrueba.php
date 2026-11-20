<?php

namespace App\Console\Commands;

use App\Services\CobroDomicilio;
use App\Services\RutaPorCalle;
use App\Services\TarifaDomicilio;
use Illuminate\Console\Command;

/**
 * Prueba la distancia por calle: le pide a openrouteservice la ruta desde la oficina hasta un punto
 * (sin usar una guardada) y muestra los km, los minutos y el precio sugerido. Sirve para saber si la
 * clave ORS_API_KEY quedó bien puesta, sin mostrarla.
 */
class RutaPrueba extends Command
{
    protected $signature = 'ruta:prueba
        {lat=-17.38698 : Latitud del destino (por defecto, el Hospital Viedma)}
        {lng=-66.14924 : Longitud del destino}';

    protected $description = 'Prueba la distancia por calle con openrouteservice (y la clave ORS_API_KEY)';

    public function handle(): int
    {
        if (! RutaPorCalle::activa()) {
            $this->error('Falta la clave ORS_API_KEY en el .env. Después de ponerla: php artisan optimize');

            return self::FAILURE;
        }

        $lat = (float) $this->argument('lat');
        $lng = (float) $this->argument('lng');
        $ruta = RutaPorCalle::pedirYGuardar($lat, $lng);

        if ($ruta === null) {
            $this->error('openrouteservice no respondió bien. El motivo queda en storage/logs, en las líneas con "Rutas:".');

            return self::FAILURE;
        }

        $recta = TarifaDomicilio::distanciaKm($lat, $lng);
        $precio = TarifaDomicilio::precio($ruta['km']);

        $this->info('La clave funciona.');
        $this->line(sprintf(
            'Desde la oficina: %s km por calle%s (en línea recta, %s km). Precio sugerido: %s.',
            number_format($ruta['km'], 1, ',', ''),
            $ruta['minutos'] !== null ? ', unos ' . $ruta['minutos'] . ' min en auto' : '',
            number_format($recta, 1, ',', ''),
            $precio === null ? 'más lejos que el último tramo de la tarifa' : CobroDomicilio::bs($precio),
        ));

        return self::SUCCESS;
    }
}
