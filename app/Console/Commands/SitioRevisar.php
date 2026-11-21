<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Comprueba que el sitio responde: pide /up, la misma dirección que mira el aviso de afuera (Better Stack), que
 * responde bien solo si el sistema arranca y la base de datos contesta.
 *
 * Lo corre el guion de actualizar al terminar (scripts/hosting/actualizar-encarbox.sh): si una actualización rompe
 * algo, se ve en ese mismo momento. Pregunta por la web y no por dentro, porque una actualización puede dejar
 * andando los comandos y rota la página (otra versión de PHP, los permisos de storage, la configuración en caché).
 *
 * Termina con 0 si responde bien, con 1 si respondió con un error del sistema (500 y parecidos, o un 404: la
 * página de /up no está) y con 2 si desde aquí no se pudo comprobar: no se llegó al sitio, o algo de adelante
 * rechazó el pedido (un 403, un 429). Eso no dice que esté caído: puede ser que el servidor no logre llamarse a sí
 * mismo. Así el guion de actualizar no da una alarma por algo que no sabe.
 */
class SitioRevisar extends Command
{
    /** Cuántas veces pregunta antes de darlo por malo: recién actualizado, el primer pedido puede tropezar. */
    public const INTENTOS = 3;

    public const SEGUNDOS_ENTRE_INTENTOS = 3;

    /** Cuánto espera cada respuesta. */
    public const SEGUNDOS_DE_ESPERA = 15;

    /** Con lo que termina cuando no se pudo comprobar (no se llegó al sitio, o el pedido fue rechazado). */
    public const NO_SE_PUDO_LLEGAR = 2;

    /** Los tropiezos de la conexión más comunes, en palabras (el número es el de cURL). */
    private const MOTIVOS = [
        6 => 'no se encontró la dirección',
        7 => 'no se pudo conectar',
        28 => 'tardó demasiado en responder',
        35 => 'falló la conexión segura',
        60 => 'no se pudo comprobar el certificado',
    ];

    protected $signature = 'sitio:revisar';

    protected $description = 'Comprueba que el sitio responde (/up)';

    public function handle(): int
    {
        $direccion = rtrim((string) config('app.url'), '/') . '/up';
        $error = null;      // el último error del sistema con el que contestó (500, 404…)
        $veces = 0;         // y cuántas veces contestó con uno
        $rechazo = null;    // el último código con el que algo de adelante rechazó el pedido (403, 429…)
        $motivo = '';       // por qué no se pudo llegar, la última vez

        for ($intento = 1; $intento <= self::INTENTOS; $intento++) {
            if ($intento > 1) {
                Sleep::for(self::SEGUNDOS_ENTRE_INTENTOS)->seconds();
            }

            try {
                $respuesta = Http::withUserAgent('Encarbox sitio:revisar')
                    ->connectTimeout(10)
                    ->timeout(self::SEGUNDOS_DE_ESPERA)
                    ->get($direccion);
            } catch (Throwable $e) {
                $motivo = self::enPalabras($e->getMessage());

                continue;
            }

            if ($respuesta->successful()) {
                $this->info('El sitio responde bien: ' . $direccion . match ($intento) {
                    1 => '',
                    2 => ' (al segundo intento)',
                    default => " (al intento {$intento})",
                });

                return self::SUCCESS;
            }

            if ($respuesta->serverError() || $respuesta->status() === 404) {
                $error = $respuesta->status();
                $veces++;
            } else {
                $rechazo = $respuesta->status();
            }
        }

        if ($error !== null) {
            $cuando = $veces === self::INTENTOS ? 'en los ' . self::INTENTOS . ' intentos' : "en {$veces} de los " . self::INTENTOS . ' intentos';
            $this->error("El sitio no responde bien: respondió {$error} en {$direccion}, {$cuando}.");

            return self::FAILURE;
        }

        if ($rechazo !== null) {
            $this->error("El sitio contestó {$rechazo} a este pedido ({$direccion}): desde aquí no se pudo comprobar.");

            return self::NO_SE_PUDO_LLEGAR;
        }

        $this->error("No se pudo llegar al sitio desde aquí ({$direccion}): {$motivo}.");

        return self::NO_SE_PUDO_LLEGAR;
    }

    /** El error de la conexión, corto y sin la dirección de la ayuda de cURL. */
    private static function enPalabras(string $error): string
    {
        $error = trim(preg_replace('/\s+/', ' ', preg_replace('/\s*\(see http\S*\).*$/s', '', $error)));

        if (preg_match('/cURL error (\d+)/', $error, $numero) === 1 && isset(self::MOTIVOS[(int) $numero[1]])) {
            return self::MOTIVOS[(int) $numero[1]] . " (cURL error {$numero[1]})";
        }

        return mb_strimwidth($error !== '' ? $error : 'sin más datos', 0, 140, '…');
    }
}
