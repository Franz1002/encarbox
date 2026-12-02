<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Services\EstadoRespaldo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Los respaldos de cada noche (parte 4 del plan de seguridad): el guion del hosting
 * (scripts/hosting/respaldo-encarbox.sh), el acceso a la base que arma `respaldo:preparar` y el aviso al
 * superusuario cuando un respaldo falla o deja de correr (App\Services\EstadoRespaldo).
 *
 * El guion se prueba de verdad, con mysqldump y rclone de mentira: corre en GitHub y en la laptop (Linux);
 * en la PC de la oficina (Windows) esas pruebas se saltan.
 */
class RespaldoTest extends TestCase
{
    use RefreshDatabase;

    private string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-18 09:00:00');

        $this->carpeta = sys_get_temp_dir() . '/encarbox-respaldo-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->carpeta);
        config(['encarbox.respaldo.estado' => $this->carpeta . '/respaldo.json']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function superusuario()
    {
        $super = $this->usuario('admin', ['name' => 'Franz']);
        $super->forceFill(['superusuario' => true])->save();

        return $super->fresh();
    }

    private function estado(array $datos): void
    {
        File::put($this->carpeta . '/respaldo.json', json_encode($datos));
    }

    // ── El aviso al superusuario ─────────────────────────────────────────────────────────────

    public function test_sin_respaldos_activados_no_avisa_nada(): void
    {
        $this->assertNull(EstadoRespaldo::aviso());
    }

    public function test_con_un_respaldo_bueno_de_anoche_no_avisa_nada(): void
    {
        $this->estado(['ok' => true, 'fecha' => '2026-11-18T03:17:05-04:00', 'paso' => 'listo', 'ultimo_bueno' => '2026-11-18T03:17:05-04:00']);

        $this->assertNull(EstadoRespaldo::aviso());
    }

    public function test_si_el_respaldo_falla_lo_avisa_con_el_ultimo_bueno(): void
    {
        $this->estado(['ok' => false, 'fecha' => '2026-11-18T03:17:05-04:00', 'paso' => 'subir la base de datos al Drive', 'ultimo_bueno' => '2026-11-17T03:17:04-04:00']);

        $this->assertSame([
            'titulo' => 'El último respaldo falló',
            'lineas' => [
                'Falló al subir la base de datos al Drive, el 18 de noviembre a las 03:17.',
                'El último respaldo bueno es del 17 de noviembre a las 03:17.',
                'En el hosting, mira lo que dice ~/respaldos.log.',
            ],
        ], EstadoRespaldo::aviso());
    }

    public function test_si_deja_de_correr_lo_avisa_pasadas_30_horas(): void
    {
        $this->estado(['ok' => true, 'fecha' => '2026-11-17T03:00:00-04:00', 'paso' => 'listo', 'ultimo_bueno' => '2026-11-17T03:00:00-04:00']);

        Carbon::setTestNow('2026-11-18 08:59:00');
        $this->assertNull(EstadoRespaldo::aviso());

        Carbon::setTestNow('2026-11-18 09:01:00');
        $this->assertSame('No hay un respaldo nuevo desde hace 30 horas', EstadoRespaldo::aviso()['titulo']);

        Carbon::setTestNow('2026-11-20 10:00:00');
        $this->assertSame('No hay un respaldo nuevo desde hace 3 días', EstadoRespaldo::aviso()['titulo']);
    }

    public function test_el_aviso_lo_ve_solo_el_superusuario(): void
    {
        $this->estado(['ok' => false, 'fecha' => '2026-11-18T03:17:05-04:00', 'paso' => 'copiar la base de datos', 'ultimo_bueno' => '']);

        $this->actingAs($this->superusuario())
            ->get(Dashboard::getUrl())
            ->assertOk()
            ->assertSee('El último respaldo falló')
            ->assertSee('Todavía no hay ningún respaldo bueno.');

        $this->actingAs($this->usuario('admin'))->get(Dashboard::getUrl())->assertOk()->assertDontSee('El último respaldo falló');
    }

    // ── respaldo:preparar ────────────────────────────────────────────────────────────────────

    public function test_preparar_guarda_el_acceso_sin_mostrar_la_contrasena(): void
    {
        config(['database.connections.respaldo_prueba' => [
            'driver' => 'mysql',
            'host' => 'localhost',
            'port' => 3306,
            'database' => 'u1_encarbox',
            'username' => 'u1_usuario',
            'password' => 'una#clave"rara\x',
        ]]);
        $archivo = $this->carpeta . '/acceso.cnf';

        $salida = Artisan::call('respaldo:preparar', ['--archivo' => $archivo, '--conexion' => 'respaldo_prueba']);

        $this->assertSame(0, $salida);
        $this->assertStringNotContainsString('una#clave', Artisan::output());

        $contenido = File::get($archivo);
        $this->assertStringContainsString("[client]\nuser=\"u1_usuario\"\npassword='una#clave\"rara\\\\x'\nhost=\"localhost\"\nport=3306\n", $contenido);
        $this->assertStringContainsString("[encarbox]\nbase=u1_encarbox\n", $contenido);

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame('0600', substr(sprintf('%o', fileperms($archivo)), -4));
        }
    }

    public function test_preparar_es_solo_para_mysql(): void
    {
        $this->assertSame(1, Artisan::call('respaldo:preparar', ['--archivo' => $this->carpeta . '/acceso.cnf', '--conexion' => 'sqlite']));
        $this->assertFileDoesNotExist($this->carpeta . '/acceso.cnf');
    }

    // ── El guion del hosting, con mysqldump y rclone de mentira ─────────────────────────────

    /** Prepara un hosting de mentira en la carpeta de la prueba y corre el guion. */
    private function correrGuion(string $hoy, array $entorno = [])
    {
        if (PHP_OS_FAMILY === 'Windows' || ! is_executable('/bin/bash')) {
            $this->markTestSkipped('El guion es para el hosting (Linux): en Windows no se prueba.');
        }

        $c = $this->carpeta;
        File::ensureDirectoryExists("{$c}/sistema/storage/app/private/cobro");
        File::ensureDirectoryExists("{$c}/sistema/storage/app/private/comprobantes");
        File::ensureDirectoryExists("{$c}/sistema/storage/app/private/livewire-tmp");
        File::ensureDirectoryExists("{$c}/sistema/storage/app/private/whatsapp/2026-11");
        File::ensureDirectoryExists("{$c}/sistema/storage/app/private/capturas/7");
        File::ensureDirectoryExists("{$c}/bin");
        File::ensureDirectoryExists("{$c}/tmp");
        File::put("{$c}/sistema/storage/app/private/cobro/qr.png", 'imagen del qr');
        File::put("{$c}/sistema/storage/app/private/comprobantes/pago.jpg", 'foto del comprobante');
        File::put("{$c}/sistema/storage/app/private/livewire-tmp/subida.tmp", 'a medio subir');
        File::put("{$c}/sistema/storage/app/private/whatsapp/2026-11/1-foto.jpg", 'foto de una conversación');
        File::put("{$c}/sistema/storage/app/private/capturas/7/3-etiqueta.jpg", 'foto de una etiqueta');

        if (! File::exists("{$c}/acceso.cnf")) {
            File::put("{$c}/acceso.cnf", "[client]\nuser=\"u1\"\npassword=\"secreta-de-prueba\"\n\n[encarbox]\nbase=u1_encarbox\n");
        }

        // mysqldump de mentira: anota cómo lo llamaron y escribe una copia (o falla, o la corta, si se le pide)
        File::put("{$c}/bin/mysqldump", <<<'BASH'
            #!/usr/bin/env bash
            if [ "${1:-}" = "--help" ]; then echo "--single-transaction"; exit 0; fi
            printf '%s\n' "$@" > "$PRUEBA/mysqldump.args"
            if [ -n "${FALLAR_COPIA:-}" ]; then echo "Access denied" >&2; exit 2; fi
            echo "CREATE TABLE packages (id int);"
            if [ -z "${CORTAR_COPIA:-}" ]; then echo "-- Dump completed on 2026-11-18  3:17:05"; fi
            BASH);

        // rclone de mentira: el Drive es una carpeta de la prueba
        File::put("{$c}/bin/rclone", <<<'BASH'
            #!/usr/bin/env bash
            printf '%s\n' "$*" >> "$PRUEBA/rclone.log"
            remoto() { echo "$PRUEBA/drive/${1#falso:}"; }
            orden=$1; shift
            case $orden in
                mkdir) mkdir -p "$(remoto "$1")" ;;
                copy) destino=$(remoto "$2"); mkdir -p "$destino"
                      if [ -d "$1" ]; then cp -R "$1"/. "$destino"/; else cp "$1" "$destino"/; fi ;;
                delete) : ;;
            esac
            BASH);
        chmod("{$c}/bin/mysqldump", 0755);
        chmod("{$c}/bin/rclone", 0755);

        return Process::env($entorno + [
            'PATH' => getenv('PATH'),
            'HOME' => $c,
            'PRUEBA' => $c,
            'TMPDIR' => "{$c}/tmp",
            'ENCARBOX_SISTEMA' => "{$c}/sistema",
            'ENCARBOX_CREDENCIALES' => "{$c}/acceso.cnf",
            'ENCARBOX_RCLONE' => "{$c}/bin/rclone",
            'ENCARBOX_MYSQLDUMP' => "{$c}/bin/mysqldump",
            'ENCARBOX_DESTINO' => 'falso:Respaldos Encarbox',
            'ENCARBOX_REGISTRO' => "{$c}/respaldos.log",
            'ENCARBOX_HOY' => $hoy,
        ])->timeout(60)->run(['/bin/bash', base_path('scripts/hosting/respaldo-encarbox.sh')]);
    }

    private function estadoDelGuion(): array
    {
        return json_decode(File::get($this->carpeta . '/sistema/storage/app/respaldo.json'), true);
    }

    public function test_el_guion_sube_la_base_y_los_archivos_y_deja_el_estado(): void
    {
        $corrida = $this->correrGuion('2026-11-15');

        $this->assertTrue($corrida->successful(), $corrida->errorOutput());
        $drive = $this->carpeta . '/drive/Respaldos Encarbox';

        // La base de datos, completa, en "diarios"; el 15 del mes, también en "quincenales"
        $this->assertStringContainsString('Dump completed', gzdecode(File::get("{$drive}/diarios/encarbox-base-2026-11-15.sql.gz")));
        $this->assertFileExists("{$drive}/quincenales/encarbox-base-2026-11-15.sql.gz");
        $this->assertFileExists("{$drive}/archivos/cobro/qr.png");
        $this->assertFileExists("{$drive}/archivos/comprobantes/pago.jpg");

        // La contraseña va en el archivo de acceso, nunca en la línea de mysqldump
        $argumentos = File::lines($this->carpeta . '/mysqldump.args')->filter()->values()->all();
        $this->assertSame('--defaults-extra-file=' . $this->carpeta . '/acceso.cnf', $argumentos[0]);
        $this->assertContains('--single-transaction', $argumentos);
        $this->assertSame('u1_encarbox', end($argumentos));
        $this->assertStringNotContainsString('secreta-de-prueba', implode(' ', $argumentos));

        // Lo de livewire-tmp no se sube, ni lo de Conversaciones (se guarda 90 días; el Drive lo guardaría para
        // siempre), ni las fotos de las etiquetas del registro (se borran al registrar o al día siguiente), y lo viejo
        // se borra: 14 días los diarios, un año los quincenales
        $rclone = File::get($this->carpeta . '/rclone.log');
        $this->assertStringContainsString('--exclude livewire-tmp/**', $rclone);
        $this->assertStringContainsString('--exclude /whatsapp/**', $rclone);
        $this->assertStringContainsString('--exclude /capturas/**', $rclone);
        $this->assertStringContainsString('--backup-dir falso:Respaldos Encarbox/archivos-cambiados/2026-11-15', $rclone);
        $this->assertStringContainsString('delete falso:Respaldos Encarbox/diarios --min-age 14d', $rclone);
        $this->assertStringContainsString('delete falso:Respaldos Encarbox/quincenales --min-age 366d', $rclone);

        $estado = $this->estadoDelGuion();
        $this->assertTrue($estado['ok']);
        $this->assertSame('listo', $estado['paso']);
        $this->assertSame($estado['fecha'], $estado['ultimo_bueno']);
        $this->assertSame(2, $estado['archivos']);
        $this->assertStringContainsString('listo: base de datos', File::get($this->carpeta . '/respaldos.log'));

        // Un día que no es 1 ni 15 no va a "quincenales"
        $this->assertTrue($this->correrGuion('2026-11-16')->successful());
        $this->assertFileExists("{$drive}/diarios/encarbox-base-2026-11-16.sql.gz");
        $this->assertFileDoesNotExist("{$drive}/quincenales/encarbox-base-2026-11-16.sql.gz");
    }

    public function test_si_la_copia_falla_lo_deja_dicho_y_conserva_el_ultimo_bueno(): void
    {
        $this->assertTrue($this->correrGuion('2026-11-15')->successful());
        $bueno = $this->estadoDelGuion()['ultimo_bueno'];

        $corrida = $this->correrGuion('2026-11-16', ['FALLAR_COPIA' => '1']);

        $this->assertFalse($corrida->successful());
        $this->assertStringContainsString('falló al copiar la base de datos', $corrida->errorOutput());
        $estado = $this->estadoDelGuion();
        $this->assertFalse($estado['ok']);
        $this->assertSame('copiar la base de datos', $estado['paso']);
        $this->assertSame($bueno, $estado['ultimo_bueno']);
        $this->assertFileDoesNotExist($this->carpeta . '/drive/Respaldos Encarbox/diarios/encarbox-base-2026-11-16.sql.gz');
        $this->assertStringContainsString('FALLÓ al copiar la base de datos', File::get($this->carpeta . '/respaldos.log'));
    }

    public function test_una_copia_cortada_no_se_sube(): void
    {
        $corrida = $this->correrGuion('2026-11-16', ['CORTAR_COPIA' => '1']);

        $this->assertFalse($corrida->successful());
        $this->assertSame('revisar la copia de la base de datos', $this->estadoDelGuion()['paso']);
        $this->assertFileDoesNotExist($this->carpeta . '/drive/Respaldos Encarbox/diarios/encarbox-base-2026-11-16.sql.gz');
    }

    public function test_sin_el_acceso_a_la_base_dice_que_falta_preparar(): void
    {
        File::ensureDirectoryExists($this->carpeta);
        $corrida = $this->correrGuion('2026-11-16', ['ENCARBOX_CREDENCIALES' => $this->carpeta . '/no-existe.cnf']);

        $this->assertFalse($corrida->successful());
        $this->assertStringContainsString('php artisan respaldo:preparar', $corrida->errorOutput());
        $this->assertSame('leer la configuración', $this->estadoDelGuion()['paso']);
    }
}
