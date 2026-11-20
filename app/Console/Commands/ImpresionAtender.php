<?php

namespace App\Console\Commands;

use App\Services\ColaImpresion;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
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
     * Hace falta FFI (para llamar a Windows desde PHP), y siempre en otro php, aparte, que lo carga, la apaga y termina:
     * si FFI falla de golpe, se cae ese php y no esta ventana. El 20 de noviembre, en la PC de la oficina, cargarlo en la
     * misma ventana la hizo cerrarse sola al empezar, una y otra vez («La impresora se detuvo»), y dejó de imprimir. El
     * modo es de la consola, no del proceso: si el otro php puede, queda apagada mientras esta ventana siga abierta.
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

        $motivo = $this->apagarConOtroPhp();

        try {
            logger()->log($motivo === null ? 'info' : 'warning', $motivo === null
                ? 'Impresora: un clic adentro de la ventana no la pone en pausa (edición rápida apagada)'
                : 'Impresora: no se pudo apagar la edición rápida de la ventana (' . $motivo . '): un clic adentro la pone en pausa');
        } catch (\Throwable) {
            // El registro de esta PC no frena la impresora
        }

        return $motivo;
    }

    /**
     * Otro php, con FFI cargado, apaga la edición rápida de esta misma consola (la comparte) y termina. Lo que dice (por
     * qué no pudo) va a un archivo y no a NUL ni a una tubería: así se sabe, y en Windows una tubería sin leer puede
     * trabar al otro php. Devuelve null si pudo; si no, por qué.
     */
    private function apagarConOtroPhp(): ?string
    {
        if (! function_exists('proc_open')) {
            return 'PHP sin FFI y sin poder abrir otro php';
        }

        $salida = storage_path('app/impresion-pausa.txt');

        try {
            $proceso = proc_open(
                [PHP_BINARY, '-d', 'extension=ffi', '-d', 'ffi.enable=1', '-r', self::codigoDelOtroPhp()],
                [0 => ['pipe', 'r'], 1 => ['file', $salida, 'w'], 2 => ['redirect', 1]],
                $tuberias,
                base_path(),
            );

            if (! is_resource($proceso)) {
                return 'no se pudo abrir otro php';
            }

            fclose($tuberias[0]);

            // Tarda uno o dos segundos; si se colgara (Windows puede dejarlo esperando con un cartel de error), la ventana
            // no se queda esperando: a los 10 segundos sigue
            $hasta = microtime(true) + 10;

            while (($estado = proc_get_status($proceso))['running'] && microtime(true) < $hasta) {
                usleep(50_000);
            }

            if ($estado['running']) {
                proc_terminate($proceso);
            }

            proc_close($proceso);
            $dijo = trim((string) @file_get_contents($salida));

            // El código de salida vale la primera vez que se lo ve terminado (proc_close ya no lo tiene)
            return match (true) {
                $estado['running'] => 'el otro php tardó más de 10 segundos',
                $estado['exitcode'] === 0 => null,
                default => self::comoTermino((int) $estado['exitcode']) . ($dijo !== '' ? ': ' . Str::limit($dijo, 300) : ''),
            };
        } catch (\Throwable $e) {
            return 'otro php: ' . Str::limit($e->getMessage(), 300);
        } finally {
            @unlink($salida);
        }
    }

    /**
     * Cómo terminó el otro php, para el registro: «el otro php terminó con 1» (dijo por qué) o, si Windows lo cerró de
     * golpe, con el código de Windows en hexadecimal, que es como se busca (0xC0000005: leyó o escribió donde no debía).
     */
    private static function comoTermino(int $codigo): string
    {
        return $codigo < 0 || $codigo > 255
            ? sprintf('el otro php se cerró de golpe (0x%08X)', $codigo & 0xFFFFFFFF)
            : "el otro php terminó con {$codigo}";
    }

    /** Lo que corre el otro php: solo el cargador de clases, sin arrancar el sistema (es más rápido y no hace falta más). */
    public static function codigoDelOtroPhp(): string
    {
        return 'require ' . var_export(base_path('vendor/autoload.php'), true) . '; '
            . '$motivo = \\' . self::class . '::apagarEdicionRapida(); '
            . 'if ($motivo !== null) { echo $motivo; exit(1); } exit(0);';
    }

    /**
     * Saca ENABLE_QUICK_EDIT_MODE (0x40) del modo de la entrada de la consola, con ENABLE_EXTENDED_FLAGS (0x80): sin
     * este último, Windows no la cambia. Se abre la entrada de la consola por su nombre (CONIN$), así sirve aunque la
     * entrada de PHP venga de otro lado. Si ya estaba apagada no toca nada, y después de apagarla lo comprueba.
     *
     * Devuelve null si quedó apagada; si no, por qué (con el número de error de Windows). Pública y sin nada del sistema:
     * la llama también el php de apagarConOtroPhp().
     */
    public static function apagarEdicionRapida(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return 'no es Windows';
        }

        if (! extension_loaded('ffi')) {
            return 'PHP no tiene FFI cargado';
        }

        try {
            $windows = \FFI::cdef('
                typedef void *HANDLE;
                HANDLE CreateFileA(const char *nombre, unsigned long acceso, unsigned long compartir, void *seguridad,
                    unsigned long como, unsigned long atributos, HANDLE plantilla);
                int GetConsoleMode(HANDLE consola, unsigned long *modo);
                int SetConsoleMode(HANDLE consola, unsigned long modo);
                int CloseHandle(HANDLE objeto);
                unsigned long GetLastError(void);
            ', 'kernel32.dll');

            // Para leer y escribir (GENERIC_READ | GENERIC_WRITE), compartida, la que ya existe (OPEN_EXISTING)
            $consola = $windows->CreateFileA('CONIN$', 0xC0000000, 0x3, null, 3, 0, null);

            // INVALID_HANDLE_VALUE es -1
            if ($consola === null || \FFI::cast('intptr_t', $consola)->cdata === -1) {
                return 'no se pudo abrir la consola (error ' . $windows->GetLastError() . ')';
            }

            try {
                $modo = \FFI::new('unsigned long');

                if (! $windows->GetConsoleMode($consola, \FFI::addr($modo))) {
                    return 'no se pudo leer la consola (error ' . $windows->GetLastError() . ')';
                }

                // Ya estaba apagada (por ejemplo, desde Propiedades de la ventana): no hay nada que hacer
                if (($modo->cdata & 0x40) === 0) {
                    return null;
                }

                if (! $windows->SetConsoleMode($consola, ($modo->cdata & ~0x40) | 0x80)) {
                    return 'Windows no dejó cambiar la consola (error ' . $windows->GetLastError() . ')';
                }

                // Lo que importa es que quede apagada
                if (! $windows->GetConsoleMode($consola, \FFI::addr($modo)) || ($modo->cdata & 0x40) !== 0) {
                    return 'Windows la dejó encendida';
                }

                return null;
            } finally {
                $windows->CloseHandle($consola);
            }
        } catch (\Throwable $e) {
            return 'FFI: ' . Str::limit($e->getMessage(), 200);
        }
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
