<?php

namespace Tests\Feature;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Los guiones del hosting (scripts/hosting): actualizar, la cola, las claves de WhatsApp y el instalador de sus
 * lanzadores. Hasta el 21 de noviembre de 2026 estaban solo en la carpeta de inicio del hosting, sin copia.
 *
 * Se prueban de verdad, en un hosting de mentira armado en una carpeta de la prueba, con las mismas carpetas que el
 * de verdad (~/domains/encarbox.org/sistema). Lo que corre es una copia de cada guion puesta dentro de ese sistema
 * de mentira: como cada uno encuentra el sistema por su propia ubicación, por más que algo falle nunca tocan este
 * repositorio ni su .env. El git es de verdad y el php es de mentira: anota desde dónde y cómo lo llamaron.
 * En Windows se saltan, como las del respaldo.
 */
class GuionesHostingTest extends TestCase
{
    private const GUIONES = ['actualizar-encarbox.sh', 'cola-encarbox.sh', 'whatsapp-claves.sh', 'instalar-guiones.sh', 'clave-lectura.sh'];

    private string $carpeta;

    private string $casa;

    private string $sistema;

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY === 'Windows' || ! is_executable('/bin/bash')) {
            $this->markTestSkipped('Los guiones son para el hosting (Linux): en Windows no se prueban.');
        }

        $this->carpeta = sys_get_temp_dir() . '/encarbox-guiones-' . bin2hex(random_bytes(6));
        $this->casa = $this->carpeta . '/casa';
        $this->sistema = $this->casa . '/domains/encarbox.org/sistema';
        File::ensureDirectoryExists($this->carpeta . '/bin');
        File::ensureDirectoryExists($this->casa);

        // php de mentira: anota desde dónde y cómo lo llamaron (y lo que le llegó por la entrada, si no lleva
        // argumentos), y falla en el paso que se le pida (con 1, o con SALE_CON). El comando que revisa el sitio
        // dice un renglón, como el de verdad: el que se le pida en SITIO_DICE
        File::put($this->carpeta . '/bin/php', <<<'BASH'
            #!/usr/bin/env bash
            printf '%s|%s\n' "$PWD" "$*" >> "$PRUEBA/php.log"
            if [ -f "$PWD/storage/framework/actualizando-encarbox" ]; then echo "$*" >> "$PRUEBA/con-marca.log"; fi
            if [ "$*" = "artisan sitio:revisar" ]; then
                echo "${SITIO_DICE:-El sitio responde bien: https://encarbox.test/up}"
            else
                echo "php de mentira: $*"
            fi
            if [ $# -eq 0 ]; then cat > "$PRUEBA/php.entrada"; fi
            case " $* " in *" ${FALLA_EN:-ningun-paso} "*) echo "fallo de prueba" >&2; exit "${SALE_CON:-1}" ;; esac
            exit 0
            BASH);
        chmod($this->carpeta . '/bin/php', 0755);
    }

    protected function tearDown(): void
    {
        if (isset($this->carpeta)) {
            File::deleteDirectory($this->carpeta);
        }

        parent::tearDown();
    }

    /** El entorno de cada corrida: sin la configuración de git de quien corre las pruebas, y con el php de mentira. */
    private function entorno(array $mas = []): array
    {
        return $mas + [
            'PATH' => $this->carpeta . '/bin:' . getenv('PATH'),
            'HOME' => $this->casa,
            'PRUEBA' => $this->carpeta,
            'ENCARBOX_PHP' => $this->carpeta . '/bin/php',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_AUTHOR_NAME' => 'Prueba',
            'GIT_AUTHOR_EMAIL' => 'prueba@encarbox.test',
            'GIT_COMMITTER_NAME' => 'Prueba',
            'GIT_COMMITTER_EMAIL' => 'prueba@encarbox.test',
        ];
    }

    private function correr(array $orden, array $entorno = [], string $entrada = '', ?string $desde = null): ProcessResult
    {
        return Process::env($this->entorno($entorno))->path($desde ?? $this->carpeta)->timeout(60)->input($entrada)->run($orden);
    }

    private function git(string $donde, string ...$orden): string
    {
        $corrida = $this->correr(['git', '-c', 'commit.gpgsign=false', ...$orden], desde: $donde);
        $this->assertTrue($corrida->successful(), 'git ' . implode(' ', $orden) . ': ' . $corrida->errorOutput());

        return trim($corrida->output());
    }

    /** Las llamadas al php de mentira, sin la carpeta (que se comprueba aparte). */
    private function llamadas(): array
    {
        if (! File::exists($this->carpeta . '/php.log')) {
            return [];
        }

        return File::lines($this->carpeta . '/php.log')->filter()->map(function (string $linea): string {
            [$desde, $orden] = explode('|', $linea, 2);
            $this->assertSame($this->sistema, $desde, 'php se llamó desde otra carpeta');

            return $orden;
        })->values()->all();
    }

    /** Un sistema de mentira sin git: las carpetas y una copia de los guiones. */
    private function sistemaSuelto(): void
    {
        File::ensureDirectoryExists($this->sistema . '/scripts/hosting');

        foreach (self::GUIONES as $guion) {
            File::copy(base_path('scripts/hosting/' . $guion), $this->sistema . '/scripts/hosting/' . $guion);
        }
    }

    /**
     * Un GitHub de mentira (origen.git) con dos versiones del sistema, "primero" y "segundo", y el hosting clonado en
     * la primera. $cambio deja tocar los archivos de la segunda antes de guardarla, y $alEmpezar, los de la primera.
     */
    private function sistemaConGit(?callable $cambio = null, ?callable $alEmpezar = null): void
    {
        $origen = $this->carpeta . '/origen.git';
        $autor = $this->carpeta . '/autor';

        $this->git($this->carpeta, 'init', '--quiet', '--bare', '--initial-branch=main', $origen);
        $this->git($this->carpeta, 'init', '--quiet', '--initial-branch=main', $autor);
        $this->git($autor, 'remote', 'add', 'origin', $origen);

        File::ensureDirectoryExists($autor . '/scripts/hosting');
        foreach (self::GUIONES as $guion) {
            File::copy(base_path('scripts/hosting/' . $guion), $autor . '/scripts/hosting/' . $guion);
        }
        File::put($autor . '/artisan', "<?php // el de mentira\n");
        if ($alEmpezar) {
            $alEmpezar($autor);
        }
        $this->git($autor, 'add', '.');
        $this->git($autor, 'commit', '--quiet', '-m', 'primero');
        $this->git($autor, 'push', '--quiet', 'origin', 'main');

        File::ensureDirectoryExists(dirname($this->sistema));
        $this->git($this->carpeta, 'clone', '--quiet', '--branch', 'main', $origen, $this->sistema);

        File::put($autor . '/nuevo.txt', "lo nuevo\n");
        if ($cambio) {
            $cambio($autor);
        }
        $this->git($autor, 'add', '.');
        $this->git($autor, 'commit', '--quiet', '-m', 'segundo');
        $this->git($autor, 'push', '--quiet', 'origin', 'main');
    }

    /** Lo que hace el lanzador por su cuenta cuando el sistema no trae los guiones: lo de siempre, hasta el 21 de noviembre. */
    private const PASOS_DE_ANTES = [
        '/usr/local/bin/composer2 install --no-dev --optimize-autoloader --no-interaction --no-scripts',
        'artisan package:discover --ansi',
        'artisan filament:upgrade',
        'artisan migrate --force',
        'artisan optimize',
    ];

    /** Los pasos del guion de actualizar: al final comprueba que el sitio responde. */
    private const PASOS = [...self::PASOS_DE_ANTES, 'artisan sitio:revisar'];

    // ── actualizar ───────────────────────────────────────────────────────────────────────────

    public function test_actualizar_baja_lo_nuevo_y_corre_los_pasos_en_orden(): void
    {
        $this->sistemaConGit();

        $corrida = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/actualizar-encarbox.sh']);

        $this->assertTrue($corrida->successful(), $corrida->errorOutput());
        $this->assertMatchesRegularExpression('/^== Antes: [0-9a-f]+ primero$/m', $corrida->output());
        $this->assertFileExists($this->sistema . '/nuevo.txt');
        $this->assertSame(self::PASOS, $this->llamadas());
        $this->assertStringNotContainsString('sigo con el nuevo', $corrida->output());

        // Al terminar: dónde quedó, qué entró y que el sitio responde. Es lo último que se ve
        $this->assertMatchesRegularExpression(
            '/^== Ahora: ([0-9a-f]+) segundo\n== Entró 1 cambio:\n   \1 segundo\n== El sitio responde bien: https:\/\/encarbox\.test\/up\n\z/m',
            $corrida->output(),
        );
        $this->assertStringNotContainsString('OJO', $corrida->output());

        // Ya al día, corre los pasos igual (sirve para repetir una migración que falló), y lo dice
        File::delete($this->carpeta . '/php.log');
        $otra = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/actualizar-encarbox.sh']);

        $this->assertTrue($otra->successful(), $otra->errorOutput());
        $this->assertMatchesRegularExpression('/^== Antes: [0-9a-f]+ segundo$/m', $otra->output());
        $this->assertSame(self::PASOS, $this->llamadas());
        $this->assertStringContainsString("== No entró ningún cambio: ya estaba al día\n== El sitio responde bien", $otra->output());
        $this->assertStringNotContainsString('Entr', str_replace('No entró ningún cambio', '', $otra->output()));
    }

    public function test_actualizar_dice_todos_los_cambios_que_entraron(): void
    {
        // Tres commits nuevos de una vez (dos funciones y una nota): los dice todos, el más nuevo primero
        $this->sistemaConGit(function (string $autor): void {
            $this->git($autor, 'add', '.');
            $this->git($autor, 'commit', '--quiet', '-m', 'feat: una función');
            File::put($autor . '/otro.txt', "más\n");
            $this->git($autor, 'add', '.');
            $this->git($autor, 'commit', '--quiet', '-m', 'docs: una nota');
            File::put($autor . '/tercero.txt', "y más\n");
        });

        $corrida = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/actualizar-encarbox.sh']);

        $this->assertTrue($corrida->successful(), $corrida->errorOutput());
        $this->assertMatchesRegularExpression(
            '/^== Entraron 3 cambios:\n   [0-9a-f]+ segundo\n   [0-9a-f]+ docs: una nota\n   [0-9a-f]+ feat: una función\n== El sitio responde bien/m',
            $corrida->output(),
        );
    }

    public function test_con_muchos_cambios_dice_los_ultimos_veinte_y_cuantos_mas(): void
    {
        // El hosting sin actualizar hace rato: 23 cambios de una vez
        $this->sistemaConGit(function (string $autor): void {
            for ($n = 1; $n <= 22; $n++) {
                File::put($autor . '/nuevo.txt', "cambio {$n}\n");
                $this->git($autor, 'add', '.');
                $this->git($autor, 'commit', '--quiet', '-m', sprintf('cambio %02d', $n));
            }
            File::put($autor . '/nuevo.txt', "lo último\n");
        });

        $corrida = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/actualizar-encarbox.sh']);

        $this->assertTrue($corrida->successful(), $corrida->errorOutput());
        $this->assertStringContainsString("== Entraron 23 cambios:\n", $corrida->output());
        // Los 20 más nuevos (segundo, y del 22 al 4), y los que no se listan, contados
        $this->assertSame(20, preg_match_all('/^   [0-9a-f]+ (segundo|cambio \d\d)$/m', $corrida->output()));
        $this->assertMatchesRegularExpression('/^   [0-9a-f]+ cambio 04\n   … y 3 más\n== El sitio responde bien/m', $corrida->output());
        $this->assertStringNotContainsString('cambio 03', $corrida->output());
    }

    public function test_actualizar_cuenta_una_rama_unida_como_un_solo_cambio(): void
    {
        // Una rama con dos commits, unida con un commit de unión (como se unió la V2 a main): lo que entró a la
        // rama del hosting es la unión, no cada commit de adentro
        $this->sistemaConGit(function (string $autor): void {
            $this->git($autor, 'stash', '--quiet', '--include-untracked');
            $this->git($autor, 'checkout', '--quiet', '-b', 'una-funcion');
            File::put($autor . '/a.txt', "a\n");
            $this->git($autor, 'add', '.');
            $this->git($autor, 'commit', '--quiet', '-m', 'adentro: uno');
            File::put($autor . '/b.txt', "b\n");
            $this->git($autor, 'add', '.');
            $this->git($autor, 'commit', '--quiet', '-m', 'adentro: dos');
            $this->git($autor, 'checkout', '--quiet', 'main');
            $this->git($autor, 'merge', '--quiet', '--no-ff', '-m', 'Unión de una-funcion', 'una-funcion');
            $this->git($autor, 'stash', 'pop', '--quiet');
        });

        $corrida = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/actualizar-encarbox.sh']);

        $this->assertTrue($corrida->successful(), $corrida->errorOutput());
        $this->assertFileExists($this->sistema . '/b.txt');
        $this->assertMatchesRegularExpression(
            '/^== Entraron 2 cambios:\n   [0-9a-f]+ segundo\n   [0-9a-f]+ Unión de una-funcion\n== El sitio responde bien/m',
            $corrida->output(),
        );
        $this->assertStringNotContainsString('adentro:', $corrida->output());
    }

    public function test_si_lo_que_baja_trae_otro_guion_de_actualizar_sigue_con_ese(): void
    {
        // La versión nueva suma un paso: tiene que valer desde esta misma actualización
        $this->sistemaConGit(function (string $autor): void {
            $guion = $autor . '/scripts/hosting/actualizar-encarbox.sh';
            $nuevo = str_replace("    php artisan optimize\n", "    php artisan optimize\n    php artisan paso-nuevo\n", File::get($guion), $veces);
            $this->assertSame(1, $veces);
            File::put($guion, $nuevo);
        });

        $corrida = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/actualizar-encarbox.sh']);

        $this->assertTrue($corrida->successful(), $corrida->errorOutput());
        $this->assertStringContainsString('== El guion de actualizar cambió: sigo con el nuevo', $corrida->output());
        // Cada paso una sola vez, y el nuevo en su lugar
        $this->assertSame([...self::PASOS_DE_ANTES, 'artisan paso-nuevo', 'artisan sitio:revisar'], $this->llamadas());
        $this->assertMatchesRegularExpression('/^== Ahora: [0-9a-f]+ segundo$/m', $corrida->output());
        $this->assertSame(1, substr_count($corrida->output(), '== Antes:'));
        // El guion nuevo sabe desde dónde se actualizó: se lo pasa el que bajó lo nuevo
        $this->assertMatchesRegularExpression('/^== Entró 1 cambio:\n   [0-9a-f]+ segundo$/m', $corrida->output());
    }

    public function test_el_guion_del_hosting_de_hoy_sigue_con_el_nuevo_y_dice_que_entro(): void
    {
        // El paso de verdad: en el hosting corre el guion del 21 de noviembre (tests/Fixtures), que al bajar el
        // nuevo lo llama sin decirle desde dónde se actualizó. El nuevo lo saca de lo que recuerda git (ORIG_HEAD)
        $deHoy = File::get(base_path('tests/Fixtures/actualizar-encarbox-21-nov.sh'));
        $nuevo = File::get(base_path('scripts/hosting/actualizar-encarbox.sh'));
        $this->assertStringContainsString('exec bash "$yo" --ya-bajado' . "\n", $deHoy);
        $this->assertStringNotContainsString('sitio:revisar', $deHoy);

        $this->sistemaConGit(
            cambio: fn (string $autor) => File::put($autor . '/scripts/hosting/actualizar-encarbox.sh', $nuevo),
            alEmpezar: fn (string $autor) => File::put($autor . '/scripts/hosting/actualizar-encarbox.sh', $deHoy),
        );
        $this->assertSame($deHoy, File::get($this->sistema . '/scripts/hosting/actualizar-encarbox.sh'));

        $corrida = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/actualizar-encarbox.sh']);

        $this->assertTrue($corrida->successful(), $corrida->output() . $corrida->errorOutput());
        $this->assertSame($nuevo, File::get($this->sistema . '/scripts/hosting/actualizar-encarbox.sh'));
        $this->assertMatchesRegularExpression('/^== Antes: [0-9a-f]+ primero$/m', $corrida->output());
        $this->assertStringContainsString('== El guion de actualizar cambió: sigo con el nuevo', $corrida->output());
        // Cada paso una sola vez, y los del guion nuevo valen desde esta misma actualización
        $this->assertSame(self::PASOS, $this->llamadas());
        $this->assertMatchesRegularExpression(
            '/^== Ahora: ([0-9a-f]+) segundo\n== Entró 1 cambio:\n   \1 segundo\n== El sitio responde bien: https:\/\/encarbox\.test\/up\n\z/m',
            $corrida->output(),
        );
    }

    public function test_si_un_paso_falla_actualizar_se_detiene_ahi(): void
    {
        $this->sistemaConGit();

        $corrida = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/actualizar-encarbox.sh'], ['FALLA_EN' => 'migrate']);

        $this->assertFalse($corrida->successful());
        $this->assertSame(array_slice(self::PASOS, 0, 4), $this->llamadas());
        $this->assertStringNotContainsString('== Ahora:', $corrida->output());
        $this->assertStringNotContainsString('El sitio', $corrida->output());
    }

    public function test_actualizar_avisa_si_el_sitio_no_quedo_respondiendo(): void
    {
        $this->sistemaConGit();
        $primero = substr($this->git($this->sistema, 'rev-parse', 'HEAD'), 0, 7);

        $corrida = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/actualizar-encarbox.sh'], [
            'FALLA_EN' => 'sitio:revisar',
            'SITIO_DICE' => 'El sitio no responde bien: respondió 500 en https://encarbox.test/up, en los 3 intentos.',
        ]);

        // La actualización se hizo entera, pero termina mal y lo dice bien claro, con el commit de antes
        $this->assertSame(1, $corrida->exitCode());
        $this->assertSame(self::PASOS, $this->llamadas());
        $this->assertMatchesRegularExpression('/^== Ahora: [0-9a-f]+ segundo$/m', $corrida->output());
        $this->assertStringEndsWith(
            "== El sitio no responde bien: respondió 500 en https://encarbox.test/up, en los 3 intentos.\n"
            . "== OJO: el sitio no quedó respondiendo bien después de actualizar.\n"
            . "   Ábrelo en el navegador y pásale a Claude todo lo de arriba.\n"
            . "   Antes de actualizar estaba en {$primero}.\n",
            $corrida->output(),
        );
        // No propone ningún comando para volver atrás: eso se decide viendo qué pasó
        $this->assertStringNotContainsString('git reset', $corrida->output());
        $this->assertStringNotContainsString('git checkout', $corrida->output());
    }

    public function test_si_no_puede_comprobar_el_sitio_lo_dice_sin_dar_la_actualizacion_por_mala(): void
    {
        $this->sistemaConGit();

        // El comando termina con 2: desde el hosting no se pudo llegar al sitio (no dice que esté caído)
        $corrida = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/actualizar-encarbox.sh'], [
            'FALLA_EN' => 'sitio:revisar',
            'SALE_CON' => '2',
            'SITIO_DICE' => 'No se pudo llegar al sitio desde aquí (https://encarbox.test/up): tardó demasiado en responder (cURL error 28).',
        ]);

        $this->assertTrue($corrida->successful(), $corrida->errorOutput());
        $this->assertStringEndsWith(
            "== No se pudo llegar al sitio desde aquí (https://encarbox.test/up): tardó demasiado en responder (cURL error 28).\n"
            . "   No se pudo comprobar desde el hosting: abre el sitio en el navegador para ver que anda.\n",
            $corrida->output(),
        );
        $this->assertStringNotContainsString('OJO', $corrida->output());
    }

    // ── la cola ──────────────────────────────────────────────────────────────────────────────

    public function test_la_cola_anota_la_hora_y_atiende_una_vuelta(): void
    {
        $this->sistemaSuelto();

        // Como la tarea programada: sin $HOME y desde otra carpeta
        $corrida = $this->correr(['/bin/sh', $this->sistema . '/scripts/hosting/cola-encarbox.sh'], ['HOME' => false], desde: '/');

        $this->assertTrue($corrida->successful(), $corrida->errorOutput());
        $this->assertSame(['artisan queue:work --stop-when-empty --max-time=50'], $this->llamadas());
        // La hora de la vuelta y lo que dijo la cola quedan en la carpeta de inicio, como siempre
        $this->assertMatchesRegularExpression('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}:\d{2}\n$#', File::get($this->casa . '/cola-encarbox.ultima'));
        $this->assertStringContainsString('queue:work', File::get($this->casa . '/cola-encarbox.log'));
        $this->assertSame('', $corrida->output());
    }

    public function test_mientras_se_actualiza_la_cola_salta_su_vuelta(): void
    {
        $this->sistemaSuelto();
        $marca = $this->sistema . '/storage/framework/actualizando-encarbox';
        File::ensureDirectoryExists(dirname($marca));
        File::put($marca, "ahora\n");
        $cola = ['/bin/sh', $this->sistema . '/scripts/hosting/cola-encarbox.sh'];

        $corrida = $this->correr($cola, ['HOME' => false], desde: '/');

        $this->assertTrue($corrida->successful(), $corrida->errorOutput());
        $this->assertSame([], $this->llamadas());
        // Igual anota la hora (la tarea programada corre) y dice por qué no atendió
        $this->assertFileExists($this->casa . '/cola-encarbox.ultima');
        $this->assertStringContainsString('Se está actualizando el sistema: esta vuelta se salta', File::get($this->casa . '/cola-encarbox.log'));

        // Una marca vieja (la actualización se cortó a la mitad) no frena la cola
        touch($marca, time() - 16 * 60);
        $this->assertTrue($this->correr($cola, ['HOME' => false], desde: '/')->successful());
        $this->assertSame(['artisan queue:work --stop-when-empty --max-time=50'], $this->llamadas());
    }

    public function test_actualizar_pone_la_marca_mientras_trabaja_y_la_quita_al_terminar(): void
    {
        $this->sistemaConGit();
        $marca = $this->sistema . '/storage/framework/actualizando-encarbox';

        $corrida = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/actualizar-encarbox.sh']);

        $this->assertTrue($corrida->successful(), $corrida->errorOutput());
        // Todos los pasos (también optimize) corrieron con la marca puesta
        $this->assertSame(self::PASOS, File::lines($this->carpeta . '/con-marca.log')->filter()->values()->all());
        $this->assertFileDoesNotExist($marca);

        // Si un paso falla, la marca se quita igual
        File::delete($this->carpeta . '/con-marca.log');
        $fallida = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/actualizar-encarbox.sh'], ['FALLA_EN' => 'migrate']);
        $this->assertFalse($fallida->successful());
        $this->assertFileDoesNotExist($marca);
    }

    public function test_el_registro_de_la_cola_no_crece_sin_fin(): void
    {
        $this->sistemaSuelto();
        $registro = $this->casa . '/cola-encarbox.log';
        $cola = ['/bin/sh', $this->sistema . '/scripts/hosting/cola-encarbox.sh'];

        // Un registro chico queda entero, con lo de esta vuelta al final
        File::put($registro, "uno\ndos\ntres\n");
        $this->assertTrue($this->correr($cola, ['HOME' => false], desde: '/')->successful());
        $this->assertSame("uno\ndos\ntres\nphp de mentira: artisan queue:work --stop-when-empty --max-time=50\n", File::get($registro));

        // Pasado 1 MB (aquí, casi 2), queda lo último: unos 200 KB, desde un renglón entero
        $renglones = '';
        for ($n = 1; $n <= 30000; $n++) {
            $renglones .= sprintf("renglon %05d %s\n", $n, str_repeat('x', 50));
        }
        File::put($registro, $renglones);
        $this->assertGreaterThan(1048576, strlen($renglones));

        $corrida = $this->correr($cola, ['HOME' => false], desde: '/');

        $this->assertTrue($corrida->successful(), $corrida->errorOutput());
        clearstatcache();
        $this->assertLessThan(210000, filesize($registro));
        $this->assertGreaterThan(190000, filesize($registro));
        $quedo = File::lines($registro)->filter()->values();
        // El primero está entero (el que venía cortado se descartó) y no falta ninguno hasta el último
        $this->assertMatchesRegularExpression('/^renglon \d{5} x{50}$/', $quedo->first());
        $primero = (int) substr($quedo->first(), 8, 5);
        $this->assertSame(sprintf('renglon %05d %s', $primero + 1, str_repeat('x', 50)), $quedo->get(1));
        $this->assertSame('renglon 30000 ' . str_repeat('x', 50), $quedo->get($quedo->count() - 2));
        $this->assertSame(30000 - $primero + 2, $quedo->count());
        // Y lo de esta vuelta va al final, en el registro ya acortado
        $this->assertSame('php de mentira: artisan queue:work --stop-when-empty --max-time=50', $quedo->last());
        $this->assertFileDoesNotExist($registro . '.corto');
    }

    // ── las claves de WhatsApp ───────────────────────────────────────────────────────────────

    private const SECRETO = 'a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4';

    private function token(): string
    {
        return 'EAA' . str_repeat('Ab1', 25);
    }

    private function claves(string $entrada): ProcessResult
    {
        return $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/whatsapp-claves.sh'], entrada: $entrada);
    }

    public function test_las_claves_de_whatsapp_se_guardan_sin_mostrarse(): void
    {
        $this->sistemaSuelto();
        // Sin salto de línea al final, y con un token de antes: tiene que quedar el nuevo, una sola vez
        File::put($this->sistema . '/.env', "APP_NAME=Encarbox\nWHATSAPP_TOKEN=viejo");

        $corrida = $this->claves("123456789012345\n987654321098765\n" . self::SECRETO . "\n" . $this->token() . "\n");

        $this->assertTrue($corrida->successful(), $corrida->output() . $corrida->errorOutput());
        $this->assertSame([
            'APP_NAME=Encarbox',
            'WHATSAPP_PHONE_NUMBER_ID=123456789012345',
            'WHATSAPP_WABA_ID=987654321098765',
            'WHATSAPP_APP_SECRET=' . self::SECRETO,
            'WHATSAPP_TOKEN=' . $this->token(),
            'WHATSAPP_API_ENABLED=true',
        ], File::lines($this->sistema . '/.env')->filter()->values()->all());
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->sistema . '/.env')), -4));

        // Lo secreto no se muestra: solo cuántos caracteres llegaron
        $salida = $corrida->output() . $corrida->errorOutput();
        $this->assertStringNotContainsString(self::SECRETO, $salida);
        $this->assertStringNotContainsString($this->token(), $salida);
        $this->assertStringContainsString('Guardado (32 caracteres).', $salida);
        $this->assertStringContainsString('WHATSAPP_TOKEN: puesto', $salida);

        // Deja la configuración en caché y le pregunta a Meta (con el programa que le pasa a php por la entrada)
        $this->assertSame(['artisan optimize', ''], $this->llamadas());
        $this->assertStringContainsString('graph.facebook.com', File::get($this->carpeta . '/php.entrada'));
    }

    public function test_un_token_mal_pegado_no_se_guarda_y_whatsapp_sigue_apagado(): void
    {
        $this->sistemaSuelto();
        File::put($this->sistema . '/.env', "APP_NAME=Encarbox\n");

        $corrida = $this->claves("123456789012345\n987654321098765\n" . self::SECRETO . "\nhola\nEAAcorto\notro\n");

        $this->assertFalse($corrida->successful());
        $this->assertStringContainsString('Lo dejamos pendiente.', $corrida->output());
        $this->assertStringContainsString('WHATSAPP_TOKEN: FALTA', $corrida->output());
        $guardado = File::get($this->sistema . '/.env');
        $this->assertStringNotContainsString('WHATSAPP_TOKEN=', $guardado);
        $this->assertStringNotContainsString('WHATSAPP_API_ENABLED', $guardado);
        $this->assertSame([], $this->llamadas());
    }

    public function test_enter_sin_pegar_nada_deja_la_clave_que_ya_estaba(): void
    {
        $this->sistemaSuelto();
        $antes = "WHATSAPP_PHONE_NUMBER_ID=111111111\nWHATSAPP_WABA_ID=222222222\nWHATSAPP_APP_SECRET=" . self::SECRETO . "\nWHATSAPP_TOKEN=" . $this->token() . "\n";
        File::put($this->sistema . '/.env', $antes);

        $corrida = $this->claves("\n\n\n\n");

        $this->assertTrue($corrida->successful(), $corrida->output() . $corrida->errorOutput());
        $this->assertSame(4, substr_count($corrida->output(), 'Queda el que ya estaba.'));
        $this->assertSame($antes . "WHATSAPP_API_ENABLED=true\n", File::get($this->sistema . '/.env'));
    }

    // ── la clave de OCR.space (la lectura de las etiquetas) ───────────────────────────────────────

    private function claveLectura(string $entrada): ProcessResult
    {
        return $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/clave-lectura.sh'], entrada: $entrada);
    }

    public function test_la_clave_de_ocr_space_se_guarda_sin_mostrarse_y_se_prueba(): void
    {
        $this->sistemaSuelto();
        // Sin salto de línea al final, y con una clave de antes: tiene que quedar la nueva, una sola vez
        File::put($this->sistema . '/.env', "APP_NAME=Encarbox\nOCR_SPACE_KEY=vieja");

        $corrida = $this->claveLectura("K81234567890123\n");

        $this->assertTrue($corrida->successful(), $corrida->output() . $corrida->errorOutput());
        $this->assertSame(['APP_NAME=Encarbox', 'OCR_SPACE_KEY=K81234567890123'], File::lines($this->sistema . '/.env')->filter()->values()->all());
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->sistema . '/.env')), -4));

        // La clave no se muestra: solo cuántos caracteres llegaron
        $salida = $corrida->output() . $corrida->errorOutput();
        $this->assertStringNotContainsString('K81234567890123', $salida);
        $this->assertStringContainsString('Guardada (15 caracteres).', $salida);

        // Deja la configuración en caché y prueba la lectura con la etiqueta de ejemplo
        $this->assertSame(['artisan optimize', 'artisan etiquetas:prueba'], $this->llamadas());
    }

    public function test_una_clave_mal_pegada_no_se_guarda(): void
    {
        $this->sistemaSuelto();
        File::put($this->sistema . '/.env', "APP_NAME=Encarbox\n");

        $corrida = $this->claveLectura("hola!\ncorta\n???\n");

        $this->assertFalse($corrida->successful());
        $this->assertStringContainsString('la lectura sigue apagada', $corrida->output());
        $this->assertStringNotContainsString('OCR_SPACE_KEY', File::get($this->sistema . '/.env'));
        $this->assertSame([], $this->llamadas());
    }

    public function test_enter_sin_pegar_nada_deja_la_clave_de_ocr_space_que_ya_estaba(): void
    {
        $this->sistemaSuelto();
        File::put($this->sistema . '/.env', "OCR_SPACE_KEY=K81234567890123\n");

        $corrida = $this->claveLectura("\n");

        $this->assertTrue($corrida->successful(), $corrida->output() . $corrida->errorOutput());
        $this->assertStringContainsString('Queda la que ya estaba.', $corrida->output());
        $this->assertSame("OCR_SPACE_KEY=K81234567890123\n", File::get($this->sistema . '/.env'));
        $this->assertSame(['artisan optimize', 'artisan etiquetas:prueba'], $this->llamadas());
    }

    // ── el instalador de los lanzadores ──────────────────────────────────────────────────────

    public function test_el_instalador_pone_los_lanzadores_y_guarda_los_de_antes(): void
    {
        $this->sistemaSuelto();
        // Lo que hay hoy en el hosting: dos guiones propios (el de las claves, en esta prueba, no está)
        File::put($this->casa . '/actualizar-encarbox.sh', "#!/bin/bash\necho actualizar de antes\n");
        File::put($this->casa . '/cola-encarbox.sh', "#!/bin/sh\necho cola de antes\n");
        chmod($this->casa . '/actualizar-encarbox.sh', 0700);
        chmod($this->casa . '/cola-encarbox.sh', 0755);

        $corrida = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/instalar-guiones.sh']);

        $this->assertTrue($corrida->successful(), $corrida->errorOutput());
        $this->assertStringContainsString('actualizar-encarbox.sh: el de antes quedó en ~/guiones-antes/actualizar-encarbox.sh', $corrida->output());
        $this->assertSame("#!/bin/bash\necho actualizar de antes\n", File::get($this->casa . '/guiones-antes/actualizar-encarbox.sh'));
        $this->assertSame("#!/bin/sh\necho cola de antes\n", File::get($this->casa . '/guiones-antes/cola-encarbox.sh'));
        $this->assertFileDoesNotExist($this->casa . '/guiones-antes/whatsapp-claves.sh');

        foreach (['actualizar-encarbox.sh' => '0700', 'cola-encarbox.sh' => '0755', 'whatsapp-claves.sh' => '0755'] as $guion => $permisos) {
            $lanzador = File::get($this->casa . '/' . $guion);
            $this->assertStringContainsString('Lanzador de Encarbox', $lanzador);
            $this->assertStringContainsString('GUION="' . $this->sistema . '/scripts/hosting/' . $guion . '"', $lanzador);
            // Con los permisos del que había (el que no había, para poder correrlo)
            $this->assertSame($permisos, substr(sprintf('%o', fileperms($this->casa . '/' . $guion)), -4));
            $this->assertFileDoesNotExist($this->casa . '/' . $guion . '.nuevo');
        }

        // El lanzador de la cola llama al guion del repositorio, también sin $HOME (la tarea programada)
        $vuelta = $this->correr(['/bin/sh', $this->casa . '/cola-encarbox.sh'], ['HOME' => false], desde: '/');
        $this->assertTrue($vuelta->successful(), $vuelta->errorOutput());
        $this->assertSame(['artisan queue:work --stop-when-empty --max-time=50'], $this->llamadas());

        // Otra vez: no vuelve a guardar los lanzadores como si fueran "los de antes"
        $otra = $this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/instalar-guiones.sh']);
        $this->assertTrue($otra->successful(), $otra->errorOutput());
        $this->assertStringNotContainsString('el de antes quedó', $otra->output());
        $this->assertCount(2, File::files($this->casa . '/guiones-antes'));

        // El comando para volver no se muestra como un paso más (el 21 de noviembre se corrió después de instalar)
        $this->assertStringNotContainsString('cp -p', $corrida->output());
        $this->assertStringContainsString('Si todo anda, no hay que hacer nada más.', $corrida->output());
    }

    public function test_si_se_vuelve_a_los_de_antes_el_instalador_no_los_guarda_dos_veces(): void
    {
        $this->sistemaSuelto();
        File::put($this->casa . '/actualizar-encarbox.sh', "#!/bin/bash\necho actualizar de antes\n");
        File::put($this->casa . '/cola-encarbox.sh', "#!/bin/sh\necho cola de antes\n");
        $instalar = ['/bin/bash', $this->sistema . '/scripts/hosting/instalar-guiones.sh'];
        $this->assertTrue($this->correr($instalar)->successful());

        // Se vuelve a los de antes (cp -p ~/guiones-antes/*.sh ~/) y se instala de nuevo, como pasó en el hosting
        File::copy($this->casa . '/guiones-antes/actualizar-encarbox.sh', $this->casa . '/actualizar-encarbox.sh');
        File::copy($this->casa . '/guiones-antes/cola-encarbox.sh', $this->casa . '/cola-encarbox.sh');

        $otra = $this->correr($instalar);

        $this->assertTrue($otra->successful(), $otra->errorOutput());
        $this->assertStringContainsString('cola-encarbox.sh: el de antes ya estaba guardado en ~/guiones-antes/cola-encarbox.sh', $otra->output());
        $this->assertStringNotContainsString('el de antes quedó', $otra->output());
        $this->assertCount(2, File::files($this->casa . '/guiones-antes'));
        $this->assertStringContainsString('Lanzador de Encarbox', File::get($this->casa . '/cola-encarbox.sh'));

        // Uno distinto del guardado (alguien lo cambió en el hosting) sí se guarda, aparte y con la fecha
        File::put($this->casa . '/cola-encarbox.sh', "#!/bin/sh\necho cola cambiada a mano\n");

        $tercera = $this->correr($instalar);

        $this->assertTrue($tercera->successful(), $tercera->errorOutput());
        $this->assertMatchesRegularExpression('#cola-encarbox\.sh: el de antes quedó en ~/guiones-antes/cola-encarbox\.sh\.\d{8}-\d{6}#', $tercera->output());
        $this->assertCount(3, File::files($this->casa . '/guiones-antes'));
        $this->assertSame("#!/bin/sh\necho cola de antes\n", File::get($this->casa . '/guiones-antes/cola-encarbox.sh'));

        // Y ese, si vuelve a aparecer, tampoco se guarda dos veces: se compara con todos los guardados
        File::put($this->casa . '/cola-encarbox.sh', "#!/bin/sh\necho cola cambiada a mano\n");

        $cuarta = $this->correr($instalar);

        $this->assertTrue($cuarta->successful(), $cuarta->errorOutput());
        $this->assertMatchesRegularExpression('#cola-encarbox\.sh: el de antes ya estaba guardado en ~/guiones-antes/cola-encarbox\.sh\.\d{8}-\d{6}#', $cuarta->output());
        $this->assertStringNotContainsString('el de antes quedó', $cuarta->output());
        $this->assertCount(3, File::files($this->casa . '/guiones-antes'));
        $this->assertStringContainsString('Lanzador de Encarbox', File::get($this->casa . '/cola-encarbox.sh'));
    }

    public function test_sin_el_guion_del_repositorio_la_cola_se_atiende_igual(): void
    {
        $this->sistemaSuelto();
        $this->assertTrue($this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/instalar-guiones.sh'])->successful());

        // El sistema vuelve a una versión de antes del 21 de noviembre, que no trae los guiones
        File::deleteDirectory($this->sistema . '/scripts');

        $vuelta = $this->correr(['/bin/sh', $this->casa . '/cola-encarbox.sh'], ['HOME' => false], desde: '/');

        $this->assertTrue($vuelta->successful(), $vuelta->errorOutput());
        $this->assertSame(['artisan queue:work --stop-when-empty --max-time=50'], $this->llamadas());
        $this->assertMatchesRegularExpression('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}:\d{2}\n$#', File::get($this->casa . '/cola-encarbox.ultima'));
        $this->assertStringContainsString('queue:work', File::get($this->casa . '/cola-encarbox.log'));

        // El de las claves, que no corre solo, lo dice y no hace nada
        $claves = $this->correr(['/bin/bash', $this->casa . '/whatsapp-claves.sh']);
        $this->assertFalse($claves->successful());
        $this->assertStringContainsString('actualiza el sistema primero', $claves->output());
    }

    public function test_el_lanzador_de_actualizar_sirve_con_el_guion_y_sin_el(): void
    {
        $this->sistemaConGit();
        $this->assertTrue($this->correr(['/bin/bash', $this->sistema . '/scripts/hosting/instalar-guiones.sh'])->successful());

        // Con el guion del repositorio: lo de siempre
        $corrida = $this->correr(['/bin/bash', $this->casa . '/actualizar-encarbox.sh']);
        $this->assertTrue($corrida->successful(), $corrida->errorOutput());
        $this->assertMatchesRegularExpression('/^== Ahora: [0-9a-f]+ segundo$/m', $corrida->output());
        $this->assertSame(self::PASOS, $this->llamadas());

        // Una vuelta atrás a una versión sin los guiones: el lanzador actualiza igual, y los guiones vuelven
        $this->git($this->sistema, 'rm', '--quiet', '-r', 'scripts');
        $this->git($this->sistema, 'commit', '--quiet', '-m', 'sin guiones');
        $sinGuiones = $this->git($this->sistema, 'rev-parse', 'HEAD');
        $this->git($this->sistema, 'push', '--quiet', 'origin', 'main');
        $this->git($this->carpeta . '/autor', 'pull', '--quiet', 'origin', 'main');
        $this->git($this->carpeta . '/autor', 'revert', '--no-edit', 'HEAD');
        $this->git($this->carpeta . '/autor', 'push', '--quiet', 'origin', 'main');
        $this->assertFileDoesNotExist($this->sistema . '/scripts/hosting/actualizar-encarbox.sh');
        File::delete($this->carpeta . '/php.log');

        $otra = $this->correr(['/bin/bash', $this->casa . '/actualizar-encarbox.sh']);

        $this->assertTrue($otra->successful(), $otra->errorOutput());
        $this->assertStringContainsString('== Antes: ' . substr($sinGuiones, 0, 7), $otra->output());
        // Lo de siempre, por su cuenta: el paso que revisa el sitio es del guion del repositorio
        $this->assertSame(self::PASOS_DE_ANTES, $this->llamadas());
        $this->assertFileExists($this->sistema . '/scripts/hosting/actualizar-encarbox.sh');
    }
}
