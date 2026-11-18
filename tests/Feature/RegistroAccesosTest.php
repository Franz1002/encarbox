<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\IniciarSesion;
use App\Filament\Resources\AccesoResource;
use App\Filament\Resources\AccesoResource\Pages\ListAccesos;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Acceso;
use App\Models\User;
use App\Services\BloqueoCuentas;
use App\Support\Navegador;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El registro de accesos (plan de seguridad del 17 de noviembre; App\Models\Acceso): cada inicio de sesión,
 * bien o mal, los bloqueos y las sesiones cerradas, con la conexión y el equipo. Solo lo ve el superusuario,
 * nadie lo cambia y se guarda un año.
 */
class RegistroAccesosTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'la-clave-correcta-123';

    private const CHROME_ANDROID = 'Mozilla/5.0 (Linux; Android 13; SM-A145M) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-17 19:47:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un intento de iniciar sesión, como desde la pantalla (las pruebas llegan desde 127.0.0.1). */
    private function intentar(string $correo, string $clave)
    {
        return Livewire::test(IniciarSesion::class)
            ->fillForm(['email' => $correo, 'password' => $clave])
            ->call('authenticate');
    }

    private function superusuario(): User
    {
        $super = $this->usuario('admin', ['name' => 'Franz', 'email' => 'franz@ejemplo.invalid']);
        $super->forceFill(['superusuario' => true])->save();

        return $super->fresh();
    }

    /** Lo que quedó anotado, del más viejo al más nuevo. */
    private function anotados()
    {
        return Acceso::query()->orderBy('id')->get();
    }

    public function test_una_entrada_queda_anotada_con_la_conexion_y_el_equipo(): void
    {
        $caja = $this->usuario('cajero', ['email' => 'caja@ejemplo.invalid', 'password' => self::CLAVE]);

        $this->intentar('caja@ejemplo.invalid', self::CLAVE)->assertHasNoFormErrors();
        $this->assertTrue(Filament::auth()->check());

        $acceso = $this->anotados()->sole();
        $this->assertSame('ingreso', $acceso->tipo);
        $this->assertSame($caja->id, $acceso->user_id);
        $this->assertSame('caja@ejemplo.invalid', $acceso->correo);
        $this->assertSame('127.0.0.1', $acceso->ip);
        $this->assertNotEmpty($acceso->equipo);
        $this->assertFalse($acceso->sospechoso);
        $this->assertSame('2026-11-17 19:47:00', $acceso->created_at->format('Y-m-d H:i:s'));
    }

    public function test_una_contrasena_equivocada_queda_anotada_con_lo_que_se_escribio(): void
    {
        $caja = $this->usuario('cajero', ['email' => 'caja@ejemplo.invalid', 'password' => self::CLAVE]);

        $this->intentar('caja@ejemplo.invalid', 'otra-clave');
        // Un correo sin cuenta también: se ve qué correos están probando
        $this->intentar('Quien@Ejemplo.invalid', 'otra-clave');

        [$conCuenta, $sinCuenta] = $this->anotados()->all();

        $this->assertSame(['fallido', $caja->id, 'caja@ejemplo.invalid'], [$conCuenta->tipo, $conCuenta->user_id, $conCuenta->correo]);
        $this->assertSame(['fallido', null, 'quien@ejemplo.invalid'], [$sinCuenta->tipo, $sinCuenta->user_id, $sinCuenta->correo]);
        $this->assertFalse($sinCuenta->sospechoso);

        // La contraseña escrita no se guarda en ningún lado
        $this->assertDatabaseMissing('accesos', ['detalle' => 'otra-clave']);
    }

    public function test_una_cuenta_desactivada_queda_anotada_como_fallida_y_dice_por_que(): void
    {
        $this->usuario('cajero', ['email' => 'baja@ejemplo.invalid', 'password' => self::CLAVE, 'activo' => false]);

        $this->intentar('baja@ejemplo.invalid', self::CLAVE);

        $this->assertFalse(Filament::auth()->check());
        $acceso = $this->anotados()->sole();
        $this->assertSame('fallido', $acceso->tipo);
        $this->assertSame('La cuenta está desactivada', $acceso->detalle);
    }

    public function test_el_bloqueo_y_los_intentos_con_la_cuenta_bloqueada_son_sospechosos(): void
    {
        $caja = $this->usuario('cajero', ['email' => 'caja@ejemplo.invalid', 'password' => self::CLAVE]);

        foreach (range(1, BloqueoCuentas::INTENTOS) as $vez) {
            $this->intentar('caja@ejemplo.invalid', 'otra-' . $vez);
        }

        // Bloqueada, ni la contraseña correcta entra: también queda anotado
        $this->intentar('caja@ejemplo.invalid', self::CLAVE);

        $tipos = $this->anotados()->map(fn (Acceso $a) => [$a->tipo, $a->sospechoso])->all();
        $this->assertSame([
            ['fallido', false],
            ['fallido', false],
            ['fallido', false],
            ['fallido', false],
            // El quinto fallo desde una misma conexión ya es sospechoso, y bloquea la cuenta
            ['fallido', true],
            ['bloqueo', true],
            ['bloqueada', true],
        ], $tipos);

        $bloqueo = Acceso::query()->where('tipo', 'bloqueo')->sole();
        $this->assertSame($caja->id, $bloqueo->user_id);
        $this->assertSame('Hasta las 19:52, por 5 contraseñas equivocadas', $bloqueo->detalle);
        // Lo sospechoso dice por qué
        $this->assertSame('Van 5 intentos fallidos seguidos desde esta conexión en la última hora.', Acceso::query()->where('tipo', 'fallido')->latest('id')->first()->detalle);
        $this->assertSame('Bloqueada hasta las 19:52. Van 6 intentos fallidos seguidos desde esta conexión en la última hora.', Acceso::query()->where('tipo', 'bloqueada')->sole()->detalle);
    }

    public function test_quitar_el_bloqueo_queda_anotado_con_quien_lo_quito(): void
    {
        $caja = $this->usuario('cajero', ['name' => 'Caja de prueba', 'email' => 'caja@ejemplo.invalid']);
        $super = $this->superusuario();

        foreach (range(1, BloqueoCuentas::INTENTOS) as $vez) {
            BloqueoCuentas::fallo('caja@ejemplo.invalid');
        }

        $this->actingAs($super);
        Livewire::test(ListUsers::class)->callTableAction('quitarBloqueo', $caja);

        $desbloqueo = Acceso::query()->where('tipo', 'desbloqueo')->sole();
        $this->assertSame($caja->id, $desbloqueo->user_id);
        $this->assertSame('Lo quitó Franz', $desbloqueo->detalle);
    }

    public function test_demasiados_intentos_desde_una_conexion_quedan_anotados(): void
    {
        $caja = $this->usuario('cajero', ['email' => 'caja@ejemplo.invalid', 'password' => self::CLAVE]);

        // Cinco correos distintos en el mismo minuto: ninguna cuenta se bloquea, pero la conexión es sospechosa
        foreach (range(1, 5) as $vez) {
            $this->intentar("prueba{$vez}@ejemplo.invalid", 'otra-clave');
        }

        // El sexto lo frena el panel (5 por minuto por conexión), aunque la contraseña sea la correcta
        $this->intentar('caja@ejemplo.invalid', self::CLAVE);
        $this->assertFalse(Filament::auth()->check());

        $ultimo = $this->anotados()->last();
        $this->assertSame('demasiados', $ultimo->tipo);
        $this->assertSame($caja->id, $ultimo->user_id);
        $this->assertTrue($ultimo->sospechoso);
        $this->assertSame([false, false, false, false, true], $this->anotados()->where('tipo', 'fallido')->pluck('sospechoso')->all());
    }

    public function test_entrar_despues_de_varios_fallos_con_esa_cuenta_es_sospechoso(): void
    {
        $this->usuario('cajero', ['email' => 'caja@ejemplo.invalid', 'password' => self::CLAVE]);

        foreach (range(1, Acceso::FALLOS_ANTES_DE_ENTRAR) as $vez) {
            $this->intentar('caja@ejemplo.invalid', 'otra-' . $vez);
        }

        $this->intentar('caja@ejemplo.invalid', self::CLAVE)->assertHasNoFormErrors();

        $ingreso = Acceso::query()->where('tipo', 'ingreso')->sole();
        $this->assertTrue($ingreso->sospechoso);
        $this->assertSame('Entró después de 3 intentos fallidos con esta cuenta en la última hora.', $ingreso->detalle);

        // La siguiente vez que entra, los fallos de antes de esa entrada ya no cuentan
        Filament::auth()->logout();
        $this->intentar('caja@ejemplo.invalid', self::CLAVE)->assertHasNoFormErrors();
        $this->assertFalse(Acceso::query()->where('tipo', 'ingreso')->latest('id')->first()->sospechoso);
    }

    public function test_en_la_oficina_los_errores_de_los_companeros_no_se_suman(): void
    {
        // En la oficina todos salen a internet por la misma conexión
        $this->usuario('cajero', ['email' => 'caja@ejemplo.invalid', 'password' => self::CLAVE]);
        $this->usuario('admin', ['email' => 'socio@ejemplo.invalid', 'password' => self::CLAVE]);

        $this->intentar('socio@ejemplo.invalid', 'otra-1');
        $this->intentar('socio@ejemplo.invalid', 'otra-2');
        $this->intentar('soci@ejemplo.invalid', 'otra-3');

        // Los errores del socio no hacen sospechosa la entrada de caja
        $this->intentar('caja@ejemplo.invalid', self::CLAVE)->assertHasNoFormErrors();
        Filament::auth()->logout();

        // Y después de una entrada correcta, la conexión vuelve a contar desde cero: 6 errores en la hora, pero no seguidos
        Carbon::setTestNow(now()->addMinute()); // el panel deja 5 intentos por minuto desde una conexión
        $this->intentar('socio@ejemplo.invalid', 'otra-4');
        $this->intentar('soci@ejemplo.invalid', 'otra-5');
        $this->intentar('soci@ejemplo.invalid', 'otra-6');
        $this->intentar('caja@ejemplo.invalid', self::CLAVE)->assertHasNoFormErrors();

        $this->assertSame(0, Acceso::query()->where('sospechoso', true)->count());
    }

    public function test_entrar_desde_una_conexion_con_muchos_fallos_seguidos_es_sospechoso(): void
    {
        // Alguien prueba una contraseña con varios correos, y con uno entra
        $this->usuario('cajero', ['email' => 'caja@ejemplo.invalid', 'password' => self::CLAVE]);

        foreach (range(1, Acceso::FALLOS_SOSPECHOSOS) as $vez) {
            $this->intentar("prueba{$vez}@ejemplo.invalid", 'otra-clave');
        }

        Carbon::setTestNow(now()->addMinute()); // el panel deja 5 intentos por minuto desde una conexión
        $this->intentar('caja@ejemplo.invalid', self::CLAVE)->assertHasNoFormErrors();

        $ingreso = Acceso::query()->where('tipo', 'ingreso')->sole();
        $this->assertTrue($ingreso->sospechoso);
        $this->assertSame('Entró desde una conexión con 5 intentos fallidos seguidos en la última hora.', $ingreso->detalle);
    }

    public function test_los_fallos_de_otra_conexion_o_de_hace_mas_de_una_hora_no_cuentan(): void
    {
        $caja = $this->usuario('cajero', ['email' => 'caja@ejemplo.invalid', 'password' => self::CLAVE]);

        // De otra conexión, con otros correos, ahora
        foreach (range(1, 6) as $vez) {
            Acceso::create(['tipo' => 'fallido', 'correo' => "prueba{$vez}@ejemplo.invalid", 'ip' => '200.87.10.20']);
        }

        // Con esta cuenta y desde esta conexión, pero hace más de una hora
        Carbon::setTestNow('2026-11-17 18:40:00');
        foreach (range(1, 6) as $vez) {
            Acceso::create(['tipo' => 'fallido', 'user_id' => $caja->id, 'correo' => 'caja@ejemplo.invalid', 'ip' => '127.0.0.1']);
        }
        Carbon::setTestNow('2026-11-17 19:47:00');

        $this->intentar('caja@ejemplo.invalid', self::CLAVE)->assertHasNoFormErrors();

        $this->assertFalse(Acceso::query()->where('tipo', 'ingreso')->sole()->sospechoso);
    }

    public function test_la_sesion_cerrada_por_no_usarla_queda_anotada(): void
    {
        $caja = $this->usuario('cajero');

        $this->actingAs($caja)
            ->withServerVariables(['REMOTE_ADDR' => '181.115.10.20'])
            ->withHeader('User-Agent', self::CHROME_ANDROID)
            ->postJson(route('filament.admin.sesion.inactiva'))
            ->assertOk();

        $acceso = $this->anotados()->sole();
        $this->assertSame(['inactiva', $caja->id, '181.115.10.20', 'Chrome en Android'], [$acceso->tipo, $acceso->user_id, $acceso->ip, $acceso->equipo]);
        $this->assertFalse($acceso->sospechoso);
    }

    public function test_si_el_registro_falla_igual_se_entra(): void
    {
        // Anotar nunca frena el trabajo: el error queda en el registro del sistema y se sigue
        Exceptions::fake();
        $this->usuario('cajero', ['email' => 'caja@ejemplo.invalid', 'password' => self::CLAVE]);
        Schema::drop('accesos');

        $this->intentar('caja@ejemplo.invalid', self::CLAVE)->assertHasNoFormErrors();

        $this->assertTrue(Filament::auth()->check());
        Exceptions::assertReported(QueryException::class);
    }

    public function test_solo_el_superusuario_ve_el_registro(): void
    {
        $super = $this->superusuario();

        $this->actingAs($super)->get(AccesoResource::getUrl())->assertOk()->assertSee('Registro de accesos');

        foreach (['admin', 'cajero', 'repartidor'] as $rol) {
            $this->actingAs($this->usuario($rol))->get(AccesoResource::getUrl())->assertForbidden();
            $this->assertFalse(AccesoResource::canViewAny(), "El rol {$rol} no debería ver el registro de accesos");
        }
    }

    public function test_la_lista_muestra_lo_anotado_y_filtra(): void
    {
        $super = $this->superusuario();
        $caja = $this->usuario('cajero', ['name' => 'Caja de prueba', 'email' => 'caja@ejemplo.invalid']);

        $entro = Acceso::create(['tipo' => 'ingreso', 'user_id' => $caja->id, 'correo' => 'caja@ejemplo.invalid', 'ip' => '181.115.10.20', 'equipo' => 'Chrome en Android']);
        $sospechoso = Acceso::create(['tipo' => 'fallido', 'correo' => 'quien@ejemplo.invalid', 'ip' => '200.87.10.20', 'sospechoso' => true]);

        Carbon::setTestNow('2026-11-10 09:00:00');
        $deAntes = Acceso::create(['tipo' => 'ingreso', 'user_id' => $super->id, 'correo' => 'franz@ejemplo.invalid', 'ip' => '181.115.10.21']);
        Carbon::setTestNow('2026-11-17 19:47:00');

        $this->actingAs($super);

        Livewire::test(ListAccesos::class)
            ->assertCanSeeTableRecords([$entro, $sospechoso, $deAntes])
            ->assertSee(['Entró', 'Caja de prueba', 'Contraseña equivocada', 'quien@ejemplo.invalid', 'Sin cuenta con ese correo'])
            ->filterTable('sospechoso', true)
            ->assertCanSeeTableRecords([$sospechoso])
            ->assertCanNotSeeTableRecords([$entro, $deAntes]);

        Livewire::test(ListAccesos::class)
            ->filterTable('fechas', ['desde' => '2026-11-17', 'hasta' => '2026-11-17'])
            ->assertCanSeeTableRecords([$entro, $sospechoso])
            ->assertCanNotSeeTableRecords([$deAntes]);

        // Se busca por el nombre de la cuenta o por el correo escrito
        Livewire::test(ListAccesos::class)
            ->searchTable('Caja de')
            ->assertCanSeeTableRecords([$entro])
            ->assertCanNotSeeTableRecords([$sospechoso, $deAntes]);

        Livewire::test(ListAccesos::class)
            ->searchTable('quien@')
            ->assertCanSeeTableRecords([$sospechoso])
            ->assertCanNotSeeTableRecords([$entro, $deAntes]);
    }

    public function test_el_menu_cuenta_lo_sospechoso_de_las_ultimas_24_horas(): void
    {
        $this->actingAs($this->superusuario());
        $this->assertNull(AccesoResource::getNavigationBadge());

        Carbon::setTestNow('2026-11-16 12:00:00');
        Acceso::create(['tipo' => 'bloqueo', 'correo' => 'caja@ejemplo.invalid', 'sospechoso' => true]);
        Carbon::setTestNow('2026-11-17 19:47:00');
        Acceso::create(['tipo' => 'bloqueo', 'correo' => 'caja@ejemplo.invalid', 'sospechoso' => true]);
        Acceso::create(['tipo' => 'ingreso', 'correo' => 'caja@ejemplo.invalid']);

        $this->assertSame('1', AccesoResource::getNavigationBadge());
    }

    public function test_el_registro_no_se_cambia_ni_se_borra(): void
    {
        $acceso = Acceso::create(['tipo' => 'fallido', 'correo' => 'quien@ejemplo.invalid', 'sospechoso' => true]);

        try {
            $acceso->update(['sospechoso' => false]);
            $this->fail('El registro de accesos no se debería poder cambiar');
        } catch (AuthorizationException) {
        }

        try {
            $acceso->delete();
            $this->fail('El registro de accesos no se debería poder borrar');
        } catch (AuthorizationException) {
        }

        $this->assertDatabaseHas('accesos', ['id' => $acceso->id, 'sospechoso' => true]);
    }

    public function test_se_guarda_un_ano(): void
    {
        Carbon::setTestNow('2025-11-16 10:00:00');
        $viejo = Acceso::create(['tipo' => 'ingreso', 'correo' => 'caja@ejemplo.invalid']);
        Carbon::setTestNow('2025-11-18 10:00:00');
        $deHaceCasiUnAno = Acceso::create(['tipo' => 'ingreso', 'correo' => 'caja@ejemplo.invalid']);
        Carbon::setTestNow('2026-11-17 19:47:00');

        $this->assertSame(1, Acceso::olvidarViejos());

        $this->assertModelMissing($viejo);
        $this->assertModelExists($deHaceCasiUnAno);
    }

    public function test_el_equipo_se_dice_en_corto(): void
    {
        $equipos = [
            self::CHROME_ANDROID => 'Chrome en Android',
            'Mozilla/5.0 (Linux; Android 13; SAMSUNG SM-A145M) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/26.0 Chrome/122.0.0.0 Mobile Safari/537.36' => 'Samsung Internet en Android',
            // Un celular CUBOT: la marca dice "bot", pero es un navegador
            'Mozilla/5.0 (Linux; Android 10; CUBOT X30) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36' => 'Chrome en Android',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Mobile/15E148 Safari/604.1' => 'Safari en iPhone',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/130.0.6723.90 Mobile/15E148 Safari/604.1' => 'Chrome en iPhone',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36' => 'Chrome en Windows',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 Edg/130.0.0.0' => 'Edge en Windows',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 OPR/114.0.0.0' => 'Opera en Windows',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:132.0) Gecko/20100101 Firefox/132.0' => 'Firefox en Windows',
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Safari/605.1.15' => 'Safari en Mac',
            'curl/8.5.0' => 'Un programa, no un navegador',
            'python-requests/2.31.0' => 'Un programa, no un navegador',
            '' => 'Desconocido',
        ];

        foreach ($equipos as $agente => $esperado) {
            $this->assertSame($esperado, Navegador::resumen($agente), $agente);
        }

        $this->assertSame('Desconocido', Navegador::resumen(null));
    }
}
