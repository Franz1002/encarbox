<?php

namespace App\Console\Commands;

use App\Services\ColaImpresion;
use App\Services\Contingencia;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Corre en la PC de la oficina, la que tiene la térmica. Cada pocos segundos le pregunta al
 * sistema del hosting qué tickets hay en espera, los imprime y le avisa cómo le fue.
 *
 * No usa la base de datos de esta PC: solo internet y la impresora. Necesita en el .env
 * IMPRESION_URL (la dirección del sistema) e IMPRESION_TOKEN (la misma clave que el hosting).
 */
class ImpresionAtender extends Command
{
    protected $signature = 'impresion:atender {--una-vez : Imprime lo que haya en espera y termina}';

    protected $description = 'En la PC de la oficina: imprime en la térmica los tickets que pide el sistema del hosting';

    /** Cada cuánto pregunta cuando no hay nada que imprimir. */
    private const SEGUNDOS_ENTRE_CONSULTAS = 3;

    /** Cuánto espera para volver a intentar si no hay internet o la impresora falló. */
    private const SEGUNDOS_SI_FALLA = 10;

    /**
     * Cómo termina si ya hay otra ventana atendiendo la impresora en esta PC. impresora-encarbox.bat lo mira: con este
     * código no vuelve a empezar (repetiría el aviso cada 15 segundos para siempre). Pasa, por ejemplo, si la ventana ya
     * se abrió sola al encender la PC y alguien le da doble clic al .bat.
     */
    public const YA_HAY_OTRA = 3;

    private string $url = '';

    /**
     * Tickets que ya salieron por la impresora pero el sistema todavía no lo sabe (id => descripción).
     * Se guardan en un archivo para no imprimirlos dos veces si esta ventana se cierra antes de avisar.
     */
    private array $porAvisar = [];

    /** Mientras este archivo esté tomado, hay una ventana atendiendo la impresora en esta PC. */
    private $candado = null;

    /**
     * La conexión con el sistema, que se mantiene abierta entre una consulta y la siguiente.
     * Abrir una nueva cada 3 segundos es más lento y falla más: cada apertura es una ocasión de tropezar.
     */
    private ?CurlHandler $conexion = null;

    /**
     * Lo que se le cuenta al sistema en cada consulta, para que la página "Impresora" sepa qué PC e impresora atienden y
     * por qué hubo un corte (App\Services\ColaImpresion::anotarConsulta): si es la primera consulta de esta ventana
     * (se cerró o se reinició la PC), cuántos segundos pasaron desde la última que salió bien (con la hora de esta PC:
     * solo la diferencia), cuántas fallaron mientras tanto y por qué. Nada de eso es secreto.
     */
    private bool $primera = true;

    private ?int $ultimaBien = null;

    private int $fallosDesdeLaUltima = 0;

    private ?string $motivo = null;

    /** Cada tanto, la ventana anota que sigue andando: si se traba, otra ventana lo puede decir (leerLatido). */
    private int $ultimoLatido = 0;

    /** Con el latido más viejo que esto, la otra ventana está trabada (en pausa, o colgada mandando un ticket). */
    private const SEGUNDOS_SIN_LATIDO = 120;

    /**
     * Cada cuánto se mira la impresora en Windows (scripts/oficina/estado-impresora.ps1): si existe, si está sin conexión
     * y cuánto esperan los tickets en su cola. Windows acepta los tickets aunque la térmica esté apagada o sin papel: así
     * el panel se entera (desde el 23 de noviembre). Después de mandar un ticket se mira antes, a los 30 segundos.
     */
    private const SEGUNDOS_ENTRE_MIRADAS = 60;

    private const SEGUNDOS_DESPUES_DE_IMPRIMIR = 30;

    /** Cuánto se espera a PowerShell al mirar la impresora: si tarda más, se deja para la próxima. */
    private const SEGUNDOS_PARA_MIRAR = 20;

    private int $proximaMirada = 0;

    /** Cuándo vuelve a bajar la lista para trabajar sin internet (Contingencia). */
    private int $proximaLista = 0;

    /** Si ya se avisó que no se pudo bajar la lista: se dice una vez, no cada 5 minutos. */
    private bool $listaFallo = false;

    /** Lo último que se vio de la impresora en Windows (mirarWindows), con cuándo; null si no se pudo o no hace falta. */
    private ?array $windows = null;

    /** Para anotar en el registro una sola vez por qué no se puede mirar, y no cada minuto. */
    private ?string $porQueNoSeMira = null;

    public function handle(): int
    {
        $this->url = rtrim((string) config('encarbox.impresion_url'), '/');

        if ($this->url === '' || blank(config('encarbox.impresion_token'))) {
            $this->error('Faltan IMPRESION_URL e IMPRESION_TOKEN en el .env de esta PC.');

            return self::FAILURE;
        }

        // Dos ventanas abiertas a la vez pedirían el mismo ticket y saldría repetido
        if (! $this->tomarCandado()) {
            $latido = $this->leerLatido();

            // La otra puede estar trabada: en pausa por un clic adentro (el título dice "Seleccionar"), o colgada
            $this->error($latido !== null && time() - $latido > self::SEGUNDOS_SIN_LATIDO
                ? 'Ya hay otra ventana de la impresora en esta PC, pero no anda desde las '
                    . Carbon::createFromTimestamp($latido, config('app.timezone'))->format('H:i')
                    . '. Si su título empieza con «Seleccionar», aprieta Esc en ella. Si no, ciérrala con la X y abre esta de nuevo.'
                : 'Ya hay otra ventana atendiendo la impresora en esta PC (puede estar minimizada, abajo en la barra de tareas). Esta no hace falta.');

            return self::YA_HAY_OTRA;
        }

        $this->porAvisar = $this->leerPorAvisar();
        $this->conexion = function_exists('curl_init') ? new CurlHandler() : null;
        $unaVez = (bool) $this->option('una-vez');

        $this->info('Impresora de Encarbox: "' . config('encarbox.impresora_tickets') . '" imprime lo que pide ' . $this->url);

        if (! $unaVez) {
            $this->line('Deja esta ventana abierta (puede quedar minimizada). Para terminar: Ctrl + C.');

            // En la consola de Windows, un clic adentro empieza a seleccionar texto y deja en pausa lo que escribe en ella.
            // La ventana lo apaga ella misma; si no pudo, lo dice
            if ($this->sinEdicionRapida() !== null) {
                $this->line('No hagas clic adentro: Windows la pone en pausa (el título dice «Seleccionar») y deja de imprimir. Si pasó, aprieta Esc.');
            }
        }

        // null: todavía no se sabe. Sirve para avisar una sola vez cuando la conexión cambia.
        $conectado = null;
        $fallosSeguidos = 0;
        $vueltas = 0;

        while (true) {
            // Esta ventana queda abierta todo el día: cada tanto se libera la memoria que va quedando suelta
            if (++$vueltas % 100 === 0) {
                gc_collect_cycles();
            }

            $this->anotarLatido();

            if (! $unaVez && time() >= $this->proximaMirada) {
                $this->proximaMirada = time() + self::SEGUNDOS_ENTRE_MIRADAS;
                $this->mirarWindows();
            }

            try {
                $this->avisarLoImpreso();

                $respuesta = $this->sistema()->post('/api/impresion/pendientes', $this->paraElSistema());

                if ($respuesta->status() === 403) {
                    // El sistema responde en JSON y dice por qué. Si el rechazo no viene así, lo puso el hosting antes de llegar al sistema
                    $this->error($respuesta->json() === null
                        ? 'El hosting rechazó la consulta antes de que llegue al sistema (respuesta 403).'
                        : (string) ($respuesta->json('message') ?: 'El sistema no aceptó la clave IMPRESION_TOKEN de esta PC.'));

                    return self::FAILURE;
                }

                if ($respuesta->status() === 404) {
                    $this->error('El sistema no tiene encendida la impresión en espera (IMPRESION=cola), o IMPRESION_URL está mal escrita.');

                    return self::FAILURE;
                }

                $respuesta->throw();

                $trabajos = $respuesta->json('trabajos');

                // Una respuesta que no es la del sistema (la página de un wifi que pide entrar, por ejemplo) no cuenta como conexión
                if (! is_array($trabajos)) {
                    throw new ConnectionException('la respuesta no es la del sistema');
                }

                if ($conectado !== true) {
                    $this->anotar('Conectado con el sistema. Esperando tickets…');
                    $conectado = true;
                }

                $fallosSeguidos = 0;
                $this->primera = false;
                $this->ultimaBien = time();
                $this->fallosDesdeLaUltima = 0;
                $this->motivo = null;

                $imprimio = false;
                $fallo = false;

                foreach ($trabajos as $trabajo) {
                    $resultado = $this->atender((array) $trabajo);

                    $imprimio = $imprimio || $resultado === true;
                    $fallo = $fallo || $resultado === false;
                }
            } catch (ConnectionException | RequestException $e) {
                $fallosSeguidos++;
                $this->fallosDesdeLaUltima++;
                $this->motivo = $this->motivoDelCorte($e);

                // Una consulta suelta que no llegó, estando conectado, no es un corte: se repite enseguida y sin alarma
                if ($conectado === true && $fallosSeguidos === 1 && ! $unaVez) {
                    sleep(self::SEGUNDOS_ENTRE_CONSULTAS);

                    continue;
                }

                if ($conectado !== false) {
                    // Si el sistema respondió con un error, basta su número: el texto que trae es una página entera
                    $motivo = $e instanceof RequestException
                        ? 'el sistema respondió con el error ' . $e->response->status()
                        : Str::limit(preg_replace('/\s+/', ' ', $e->getMessage()), 140);

                    $this->anotar("Sin conexión con el sistema ({$motivo}). Sigo intentando…", 'warn');
                    $conectado = false;
                }

                if ($unaVez) {
                    return self::FAILURE;
                }

                sleep(self::SEGUNDOS_SI_FALLA);

                continue;
            }

            // Con la conexión andando, cada 5 minutos: la lista para seguir entregando si después se cae (Contingencia)
            if (! $unaVez) {
                $this->bajarLista();
            }

            if ($fallo) {
                if ($unaVez) {
                    return self::FAILURE;
                }

                // Algo anda mal con la impresora: se da un respiro antes de insistir
                sleep(self::SEGUNDOS_SI_FALLA);
            } elseif (! $imprimio) {
                if ($unaVez) {
                    // Si algo salió por la impresora y no se pudo avisar, no terminó bien
                    return $this->porAvisar === [] ? self::SUCCESS : self::FAILURE;
                }

                sleep(self::SEGUNDOS_ENTRE_CONSULTAS);
            }

            // Si imprimió algo, vuelve a preguntar enseguida: avisa lo impreso y pide lo que siga en espera
        }
    }

    /**
     * Baja la lista de los paquetes que esperan y la guarda como una página que se abre sin internet
     * (App\Services\Contingencia). Nunca frena la impresión: si falla, queda la lista de antes y se intenta en un minuto.
     */
    private function bajarLista(): void
    {
        if (time() < $this->proximaLista) {
            return;
        }

        try {
            $lista = $this->sistema()->post('/api/impresion/contingencia')->throw()->json();

            if (! is_array($lista) || ! isset($lista['paquetes']) || ! is_array($lista['paquetes'])) {
                throw new \RuntimeException('la respuesta no es la del sistema');
            }

            $ruta = Storage::disk('local')->path(Contingencia::ARCHIVO);
            @mkdir(dirname($ruta), 0775, true);

            // Se escribe aparte y se cambia de una vez: quien la tenga abierta nunca la encuentra a medias
            $temporal = $ruta . '.nueva';
            file_put_contents($temporal, Contingencia::pagina($lista));
            rename($temporal, $ruta);

            if ($this->listaFallo || $this->proximaLista === 0) {
                $this->anotar('Lista para trabajar sin internet al día: ' . $ruta);
            }

            $this->listaFallo = false;
            $this->proximaLista = time() + Contingencia::SEGUNDOS_ENTRE_BAJADAS;
        } catch (\Throwable $e) {
            if (! $this->listaFallo) {
                $this->anotar('No se pudo guardar la lista para trabajar sin internet (' . Str::limit($e->getMessage(), 120) . '). Queda la de antes; lo intento de nuevo en un minuto.', 'warn');
            }

            $this->listaFallo = true;
            $this->proximaLista = time() + 60;
        }
    }

    /**
     * Imprime un ticket y deja anotado que hay que avisar.
     * Devuelve true si lo imprimió, false si la impresora falló y null si no había nada que hacer.
     */
    private function atender(array $trabajo): ?bool
    {
        $id = (int) ($trabajo['id'] ?? 0);
        $descripcion = (string) ($trabajo['descripcion'] ?? 'Ticket');

        // Ya salió por la impresora en una vuelta anterior y solo falta avisar: no se imprime dos veces
        if ($id === 0 || isset($this->porAvisar[$id])) {
            return null;
        }

        try {
            $bytes = base64_decode((string) ($trabajo['datos'] ?? ''), true);

            if ($bytes === false || $bytes === '') {
                throw new \RuntimeException('El ticket llegó vacío.');
            }

            $this->imprimir($bytes);
        } catch (\Throwable $e) {
            $this->anotar("No se pudo imprimir: {$descripcion}. " . Str::limit($e->getMessage(), 160), 'error');

            $this->sistema()->post("/api/impresion/{$id}/resultado", [
                'impresa' => false,
                'error' => Str::limit($e->getMessage(), 200),
            ]);

            return false;
        }

        $this->porAvisar[$id] = $descripcion;
        $this->guardarPorAvisar();
        $this->anotar("Impreso: {$descripcion}");

        // Si la térmica no lo saca, se queda en la cola de Windows: se mira antes de lo habitual
        $this->proximaMirada = min($this->proximaMirada, time() + self::SEGUNDOS_DESPUES_DE_IMPRIMIR);

        return true;
    }

    /**
     * Lo que va en cada consulta (mira las propiedades de arriba): el nombre de esta PC y de su impresora ("archivo" en el
     * modo de prueba, sin la ruta; sin usuario ni contraseña), y cómo le fue desde la última consulta que salió bien.
     *
     * @return array<string, mixed>
     */
    private function paraElSistema(): array
    {
        $impresora = (string) config('encarbox.impresora_tickets');

        return [
            'pc' => Str::limit((string) (gethostname() ?: ''), 60, ''),
            // Sin usuario ni contraseña ("smb://usuario:clave@PC2/TICKET"): eso no sale de esta PC
            'impresora' => str_starts_with($impresora, 'archivo:') ? 'archivo' : Str::limit(ColaImpresion::sinCredenciales($impresora), 60, ''),
            'primera' => $this->primera,
            'silencio' => $this->ultimaBien !== null ? max(0, time() - $this->ultimaBien) : null,
            'fallos' => $this->fallosDesdeLaUltima,
            'motivo' => $this->motivo,
        ] + self::windowsParaElSistema($this->windows);
    }

    /**
     * Lo último que se vio de la impresora en Windows, para la consulta: "w_edad" son los segundos desde que se miró (la
     * espera del ticket más viejo va con esos segundos sumados, si seguía esperando). Sin nada visto, no va nada.
     *
     * @return array<string, int|string>
     */
    public static function windowsParaElSistema(?array $visto, ?int $ahora = null): array
    {
        if ($visto === null) {
            return [];
        }

        $edad = max(0, ($ahora ?? time()) - (int) $visto['en']);

        return [
            'w_existe' => (int) $visto['existe'],
            'w_sinconexion' => (int) $visto['sinconexion'],
            'w_problema' => (string) $visto['problema'],
            'w_trabajos' => (int) $visto['trabajos'],
            'w_espera' => (int) $visto['trabajos'] > 0 ? (int) $visto['espera'] + $edad : 0,
            'w_edad' => $edad,
        ];
    }

    /**
     * Mira la impresora en Windows con scripts/oficina/estado-impresora.ps1 y guarda lo que vio para la próxima consulta.
     * Solo en Windows y con una impresora de esta PC (no en el modo de prueba ni una compartida desde otra PC). Nunca
     * frena la impresora: si no se puede mirar, lo anota una vez en el registro de esta PC y sigue.
     */
    private function mirarWindows(): void
    {
        $impresora = (string) config('encarbox.impresora_tickets');

        if (PHP_OS_FAMILY !== 'Windows' || $impresora === '' || str_starts_with($impresora, 'archivo:') || str_contains($impresora, '://')) {
            $this->windows = null;

            return;
        }

        [$codigo, $dijo] = $this->correrPowershell(
            self::comandoPowershell('estado-impresora.ps1', ['-Nombre', $impresora]),
            storage_path('app/impresion-windows.txt'),
            self::SEGUNDOS_PARA_MIRAR,
        );

        $visto = self::leerEstadoWindows($dijo);

        if ($codigo === 0 && $visto !== null) {
            $this->windows = $visto + ['en' => time()];
            $this->porQueNoSeMira = null;

            return;
        }

        $this->windows = null;
        $porQue = $codigo === null ? $dijo : Str::limit(trim((string) preg_replace('/\s+/u', ' ', $dijo)) ?: self::comoTermino($codigo), 200);

        if ($porQue !== $this->porQueNoSeMira) {
            $this->porQueNoSeMira = $porQue;

            try {
                logger()->warning('Impresora: no se pudo mirar la impresora en Windows (' . $porQue . ')');
            } catch (\Throwable) {
                // El registro de esta PC no frena la impresora
            }
        }
    }

    /**
     * Lo que contestó estado-impresora.ps1 ("clave=valor" por línea), o null si no dijo si existe la impresora.
     *
     * @return array{existe: bool, sinconexion: bool, problema: string, trabajos: int, espera: int}|null
     */
    public static function leerEstadoWindows(string $dijo): ?array
    {
        $datos = [];

        foreach (preg_split('/\R/u', (string) preg_replace('/^\xEF\xBB\xBF/', '', $dijo)) ?: [] as $linea) {
            if (preg_match('/^(existe|sinconexion|problema|trabajos|espera)=(.*)$/', trim($linea), $partes) === 1) {
                $datos[$partes[1]] = trim($partes[2]);
            }
        }

        if (! isset($datos['existe']) || ! in_array($datos['existe'], ['0', '1'], true)) {
            return null;
        }

        return [
            'existe' => $datos['existe'] === '1',
            'sinconexion' => ($datos['sinconexion'] ?? '0') === '1',
            'problema' => in_array($datos['problema'] ?? '', ['papel', 'tapa', 'atascada'], true) ? $datos['problema'] : '',
            'trabajos' => max(0, (int) ($datos['trabajos'] ?? 0)),
            'espera' => max(0, (int) ($datos['espera'] ?? 0)),
        ];
    }

    /** Por qué no llegó una consulta, en corto y en palabras del personal (va con la próxima que salga bien). */
    private function motivoDelCorte(\Throwable $e): string
    {
        $mensaje = (string) $e->getMessage();

        return match (true) {
            $e instanceof RequestException => 'el sistema respondió con el error ' . $e->response->status(),
            str_contains($mensaje, 'la respuesta no es la del sistema') => 'respondió una página que no es la del sistema',
            str_contains($mensaje, 'Could not resolve host') => 'sin internet (no se encontró el sistema)',
            str_contains($mensaje, 'timed out'), str_contains($mensaje, 'Timeout') => 'el sistema tardó demasiado en responder',
            default => 'sin conexión con el sistema',
        };
    }

    /** Anota, como mucho cada 30 segundos, que esta ventana sigue andando (storage/app/impresion.latido). */
    private function anotarLatido(): void
    {
        if (time() - $this->ultimoLatido < 30) {
            return;
        }

        $this->ultimoLatido = time();
        @file_put_contents(storage_path('app/impresion.latido'), (string) $this->ultimoLatido);
    }

    /** Cuándo anotó la otra ventana que seguía andando (el candado no se puede leer mientras está tomado), o null. */
    private function leerLatido(): ?int
    {
        $latido = @file_get_contents(storage_path('app/impresion.latido'));

        return is_string($latido) && ctype_digit(trim($latido)) ? (int) trim($latido) : null;
    }

    /** Manda a la impresora de esta PC los bytes tal como los armó el sistema. */
    private function imprimir(string $bytes): void
    {
        $conector = ColaImpresion::conector();

        try {
            $conector->write($bytes);
        } finally {
            $conector->finalize();
        }
    }

    /** Le avisa al sistema lo que ya salió por la impresora. Lo que no se pudo avisar queda para la próxima vuelta. */
    private function avisarLoImpreso(): void
    {
        foreach (array_keys($this->porAvisar) as $id) {
            $respuesta = $this->sistema()->post("/api/impresion/{$id}/resultado", ['impresa' => true]);

            // Solo se da por avisado si quien responde es el sistema: si no, lo volvería a mandar y saldría repetido
            if ($respuesta->successful() && $respuesta->json('ok') === true) {
                unset($this->porAvisar[$id]);
                $this->guardarPorAvisar();
            }
        }
    }

    private function sistema(): PendingRequest
    {
        $clave = (string) config('encarbox.impresion_token');

        // La clave va dos veces: hay servidores que no le pasan el encabezado "Authorization" a PHP
        $pedido = Http::baseUrl($this->url)
            ->withToken($clave)
            ->withHeaders(['X-Encarbox-Clave' => $clave])
            ->withUserAgent('Encarbox-Impresora/1.0')
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(25)
            ->withOptions(['verify' => $this->certificados()]);

        // Todos los pedidos salen por la misma conexión
        return $this->conexion ? $pedido->setHandler($this->conexion) : $pedido;
    }

    /**
     * XAMPP a veces viene sin la lista de certificados configurada y PHP no puede comprobar el
     * HTTPS del hosting. Si es así y XAMPP trae su lista, se usa esa; si no, lo que diga PHP.
     */
    private function certificados(): bool|string
    {
        if (PHP_OS_FAMILY !== 'Windows' || filled(ini_get('curl.cainfo')) || filled(ini_get('openssl.cafile'))) {
            return true;
        }

        foreach (['C:/xampp/php/extras/ssl/cacert.pem', 'C:/xampp/apache/bin/curl-ca-bundle.crt'] as $lista) {
            if (is_file($lista)) {
                return $lista;
            }
        }

        return true;
    }

    /**
     * Apaga la «edición rápida» de la consola de esta ventana: con ella, un clic adentro empieza a seleccionar texto y
     * deja en pausa a la ventana (el título dice «Seleccionar») hasta que alguien aprieta Esc, y mientras tanto no imprime.
     * El instalador la apaga en el registro de Windows, pero el 20 de noviembre, en la PC de la oficina, no alcanzó: un
     * clic la puso en pausa igual. Por eso la ventana la apaga ella misma, en su propia consola, al empezar.
     *
     * Lo hace PowerShell, que viene con Windows, como otro programa que comparte esta consola: el modo es de la consola,
     * no del programa, así que queda apagada mientras esta ventana siga abierta. Antes lo hacía PHP con FFI, y en la PC de
     * la oficina FFI hacía caer a PHP de golpe (0xC0000005): dentro de la ventana, la cerraba una y otra vez («La impresora
     * se detuvo») y dejaba de imprimir. Por eso va aparte: si PowerShell falla, la ventana sigue igual.
     *
     * Devuelve null si un clic adentro ya no la pone en pausa; si no, por qué, que queda en el registro de esta PC. Si
     * no se puede, lo que la apaga de verdad es Propiedades de la ventana. Fuera de Windows no hay nada que apagar.
     * Nunca frena nada.
     */
    private function sinEdicionRapida(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return null;
        }

        [$apagada, $comoFue] = $this->apagarConPowershell();

        // Por si PowerShell le dejó otro título: la ventana se reconoce por el suyo, también en la barra de tareas
        if (function_exists('cli_set_process_title')) {
            @cli_set_process_title('Impresora de Encarbox');
        }

        try {
            logger()->log($apagada ? 'info' : 'warning', $apagada
                ? 'Impresora: un clic adentro de la ventana no la pone en pausa (' . $comoFue . ')'
                : 'Impresora: no se pudo apagar la edición rápida de la ventana (' . $comoFue . '): un clic adentro la pone en pausa');
        } catch (\Throwable) {
            // El registro de esta PC no frena la impresora
        }

        return $apagada ? null : $comoFue;
    }

    /** Cuánto se espera a PowerShell: tarda unos segundos, y más la primera vez después de encender la PC. */
    private const SEGUNDOS_POWERSHELL = 30;

    /**
     * Corre scripts/oficina/apagar-pausa-por-clic.ps1 y espera a que termine. Lo que contesta va a un archivo y no a NUL
     * ni a una tubería: así se sabe, y en Windows una tubería sin leer puede trabarlo.
     *
     * @return array{0: bool, 1: string} si quedó apagada y, en palabras, qué pasó
     */
    private function apagarConPowershell(): array
    {
        [$codigo, $dijo] = $this->correrPowershell(
            self::comandoPowershell(),
            storage_path('app/impresion-pausa.txt'),
            self::SEGUNDOS_POWERSHELL,
        );

        // Sin código, no llegó a terminar: lo que vuelve es por qué
        return $codigo === null ? [false, $dijo] : self::comoLeFue($codigo, $dijo);
    }

    /**
     * Corre PowerShell y espera a que termine, como mucho $segundos. Lo que contesta va a un archivo y no a NUL ni a una
     * tubería: así se sabe, y en Windows una tubería sin leer puede trabarlo.
     *
     * @return array{0: ?int, 1: string} el código con que terminó y lo que dijo, o null y por qué no terminó
     */
    private function correrPowershell(array $comando, string $salida, int $segundos): array
    {
        if (! function_exists('proc_open')) {
            return [null, 'PHP no puede abrir PowerShell'];
        }

        try {
            $proceso = proc_open(
                $comando,
                [0 => ['pipe', 'r'], 1 => ['file', $salida, 'w'], 2 => ['redirect', 1]],
                $tuberias,
                base_path(),
            );

            if (! is_resource($proceso)) {
                return [null, 'no se pudo abrir PowerShell'];
            }

            // No le escribe nada: así no se queda esperando lo que viene por su entrada
            fclose($tuberias[0]);

            // Si se colgara (Windows puede dejarlo esperando con un cartel de error), la ventana no se queda esperando
            $hasta = microtime(true) + $segundos;

            while (($estado = proc_get_status($proceso))['running'] && microtime(true) < $hasta) {
                usleep(100_000);
            }

            if ($estado['running']) {
                proc_terminate($proceso);
            }

            proc_close($proceso);

            // El código de salida vale la primera vez que se lo ve terminado (proc_close ya no lo tiene)
            return $estado['running']
                ? [null, "PowerShell tardó más de {$segundos} segundos"]
                : [(int) $estado['exitcode'], (string) @file_get_contents($salida)];
        } catch (\Throwable $e) {
            return [null, 'PowerShell: ' . Str::limit($e->getMessage(), 300)];
        } finally {
            @unlink($salida);
        }
    }

    /**
     * El PowerShell de Windows (el 5.1, que viene con Windows 10 y 11), sin el perfil de la cuenta ni preguntas, y con el
     * guion aunque Windows no deje correr guiones (lo normal en una PC de casa u oficina): el permiso es solo para este.
     */
    private static function comandoPowershell(string $guion = 'apagar-pausa-por-clic.ps1', array $argumentos = []): array
    {
        $powershell = rtrim((string) (getenv('SystemRoot') ?: 'C:\Windows'), '\\') . '\System32\WindowsPowerShell\v1.0\powershell.exe';

        return [
            PHP_OS_FAMILY === 'Windows' && is_file($powershell) ? $powershell : 'powershell.exe',
            '-NoProfile',
            '-NonInteractive',
            '-ExecutionPolicy',
            'Bypass',
            '-File',
            str_replace('/', DIRECTORY_SEPARATOR, base_path('scripts/oficina/' . $guion)),
            ...$argumentos,
        ];
    }

    /**
     * Lo que contestó PowerShell, en palabras, para el registro de esta PC. Manda cómo terminó: con 0, quedó apagada.
     * Antes de su palabra puede venir otra cosa (Windows PowerShell avisa a veces que prepara sus módulos): vale la
     * última línea que es una de sus palabras.
     *
     * @return array{0: bool, 1: string}
     */
    private static function comoLeFue(int $codigo, string $dijo): array
    {
        // Sin la marca del principio (BOM) y en UTF-8: un mensaje de Windows en español puede llegar en otra página de códigos
        $dijo = (string) preg_replace('/^\xEF\xBB\xBF/', '', $dijo);

        if (! mb_check_encoding($dijo, 'UTF-8')) {
            $dijo = mb_convert_encoding($dijo, 'UTF-8', 'Windows-1252');
        }

        $palabra = null;

        foreach (array_reverse(preg_split('/\R/u', $dijo) ?: []) as $linea) {
            if (preg_match('/^(ya|ok|sigue|(abrir|leer|cambiar) \d+|error .*)$/u', trim($linea))) {
                $palabra = trim($linea);
                break;
            }
        }

        if ($codigo === 0) {
            return [true, match ($palabra) {
                'ya' => 'la edición rápida ya estaba apagada',
                'ok' => 'PowerShell apagó la edición rápida',
                default => 'PowerShell terminó bien',
            }];
        }

        $error = fn (string $palabra): string => substr($palabra, strpos($palabra, ' ') + 1);

        return [false, match (true) {
            $palabra === 'sigue' => 'Windows la dejó encendida',
            str_starts_with((string) $palabra, 'abrir ') => 'no se pudo abrir la consola (error ' . $error($palabra) . ')',
            str_starts_with((string) $palabra, 'leer ') => 'no se pudo leer la consola (error ' . $error($palabra) . ')',
            str_starts_with((string) $palabra, 'cambiar ') => 'Windows no dejó cambiar la consola (error ' . $error($palabra) . ')',
            str_starts_with((string) $palabra, 'error ') => 'PowerShell: ' . Str::limit($error($palabra), 300),
            default => self::comoTermino($codigo)
                . (trim($dijo) !== '' ? ': ' . Str::limit((string) preg_replace('/\s+/u', ' ', trim($dijo)), 300) : ''),
        }];
    }

    /**
     * Cómo terminó PowerShell, cuando no dijo una de sus palabras: «PowerShell terminó con 1» o, si Windows lo cerró de
     * golpe, con el código de Windows en hexadecimal, que es como se busca (0xC0000005: leyó o escribió donde no debía).
     */
    private static function comoTermino(int $codigo): string
    {
        return $codigo < 0 || $codigo > 255
            ? sprintf('PowerShell se cerró de golpe (0x%08X)', $codigo & 0xFFFFFFFF)
            : "PowerShell terminó con {$codigo}";
    }

    /** Toma el candado sin esperar. Se suelta solo cuando esta ventana se cierra. */
    private function tomarCandado(): bool
    {
        $this->candado = @fopen(storage_path('app/impresion.candado'), 'c');

        return $this->candado !== false && flock($this->candado, LOCK_EX | LOCK_NB);
    }

    private function anotar(string $texto, string $tipo = 'line'): void
    {
        $this->{$tipo}('[' . now()->format('H:i:s') . '] ' . $texto);

        // Queda también en el registro de esta PC (storage/logs), para revisar después cuándo se cortó o qué no salió
        try {
            logger()->log(match ($tipo) {
                'error' => 'error',
                'warn' => 'warning',
                default => 'info',
            }, 'Impresora: ' . $texto);
        } catch (\Throwable) {
            // Si el registro no se puede escribir, la impresora sigue trabajando igual
        }
    }

    private function archivoPorAvisar(): string
    {
        return storage_path('app/impresion-por-avisar.json');
    }

    private function leerPorAvisar(): array
    {
        $guardado = is_file($this->archivoPorAvisar())
            ? json_decode((string) file_get_contents($this->archivoPorAvisar()), true)
            : null;

        return is_array($guardado) ? $guardado : [];
    }

    private function guardarPorAvisar(): void
    {
        @file_put_contents($this->archivoPorAvisar(), json_encode($this->porAvisar));
    }
}
