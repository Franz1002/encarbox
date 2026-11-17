<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\IniciarSesion;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use App\Services\BloqueoCuentas;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * 5 contraseñas equivocadas bloquean la cuenta 5 minutos, y solo el superusuario quita el bloqueo antes
 * (plan de seguridad del 17 de noviembre; App\Services\BloqueoCuentas).
 */
class BloqueoCuentasTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'la-clave-correcta-123';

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

    /** Un intento de iniciar sesión, como desde la pantalla. */
    private function intentar(string $correo, string $clave)
    {
        return Livewire::test(IniciarSesion::class)
            ->fillForm(['email' => $correo, 'password' => $clave])
            ->call('authenticate');
    }

    private function errorDelCorreo($intento): string
    {
        return (string) ($intento->errors()->get('data.email')[0] ?? '');
    }

    public function test_cinco_contrasenas_equivocadas_bloquean_la_cuenta_cinco_minutos(): void
    {
        $this->usuario('cajero', ['email' => 'caja@ejemplo.invalid', 'password' => self::CLAVE]);

        $this->assertStringNotContainsString('Te queda', $this->errorDelCorreo($this->intentar('caja@ejemplo.invalid', 'otra-1')));
        $this->intentar('caja@ejemplo.invalid', 'otra-2');
        $this->assertStringContainsString('Te quedan 2 intentos', $this->errorDelCorreo($this->intentar('caja@ejemplo.invalid', 'otra-3')));
        $this->assertStringContainsString('Te queda 1 intento', $this->errorDelCorreo($this->intentar('caja@ejemplo.invalid', 'otra-4')));

        // El quinto la bloquea hasta 5 minutos después
        $this->assertStringContainsString('bloqueada hasta las 19:52', $this->errorDelCorreo($this->intentar('caja@ejemplo.invalid', 'otra-5')));

        // Bloqueada, no entra ni con la contraseña correcta (y escrita en mayúsculas, el mismo correo)
        $intento = $this->intentar('CAJA@ejemplo.invalid', self::CLAVE);
        $this->assertStringContainsString('avísale al administrador principal', $this->errorDelCorreo($intento));
        $this->assertFalse(Filament::auth()->check());

        // Pasados los 5 minutos, entra
        Carbon::setTestNow('2026-11-17 19:52:01');
        $this->intentar('caja@ejemplo.invalid', self::CLAVE)->assertHasNoFormErrors();
        $this->assertTrue(Filament::auth()->check());
    }

    public function test_entrar_bien_borra_los_fallos_de_antes(): void
    {
        $this->usuario('cajero', ['email' => 'caja@ejemplo.invalid', 'password' => self::CLAVE]);

        foreach (range(1, 4) as $vez) {
            $this->intentar('caja@ejemplo.invalid', 'otra-' . $vez);
        }

        $this->intentar('caja@ejemplo.invalid', self::CLAVE)->assertHasNoFormErrors();
        Filament::auth()->logout();
        $this->assertSame(BloqueoCuentas::INTENTOS, BloqueoCuentas::quedan('caja@ejemplo.invalid'));

        // El panel deja 5 intentos por minuto desde una conexión: el siguiente, un minuto después
        Carbon::setTestNow(now()->addMinute());
        $this->intentar('caja@ejemplo.invalid', 'otra-5');
        $this->assertNull(BloqueoCuentas::hasta('caja@ejemplo.invalid'));
    }

    public function test_un_correo_sin_cuenta_se_bloquea_igual(): void
    {
        // Así el bloqueo no le dice a nadie qué correos tienen cuenta
        foreach (range(1, 4) as $vez) {
            $this->intentar('no-existe@ejemplo.invalid', 'otra-' . $vez);
        }

        $this->assertStringContainsString('quedó bloqueada', $this->errorDelCorreo($this->intentar('no-existe@ejemplo.invalid', 'otra-5')));
    }

    public function test_los_fallos_viejos_se_olvidan(): void
    {
        foreach (range(1, 4) as $vez) {
            BloqueoCuentas::fallo('caja@ejemplo.invalid');
        }

        Carbon::setTestNow(now()->addMinutes(BloqueoCuentas::VENTANA_MINUTOS + 1));

        $this->assertNull(BloqueoCuentas::fallo('caja@ejemplo.invalid'));
        $this->assertNull(BloqueoCuentas::hasta('caja@ejemplo.invalid'));
    }

    public function test_solo_el_superusuario_quita_el_bloqueo(): void
    {
        $bloqueada = $this->usuario('cajero', ['name' => 'Caja de prueba', 'email' => 'caja@ejemplo.invalid']);
        $super = $this->usuario('admin', ['email' => 'franz@ejemplo.invalid']);
        $super->forceFill(['superusuario' => true])->save();
        $otroAdmin = $this->usuario('admin', ['email' => 'socio@ejemplo.invalid']);

        foreach (range(1, BloqueoCuentas::INTENTOS) as $vez) {
            BloqueoCuentas::fallo('caja@ejemplo.invalid');
        }

        // Otro administrador ve que está bloqueada, pero no la puede desbloquear
        $this->actingAs($otroAdmin);
        Livewire::test(ListUsers::class)
            ->assertSee('Bloqueada hasta las 19:52')
            ->assertTableActionHidden('quitarBloqueo', $bloqueada);

        // El superusuario sí
        $this->actingAs($super->fresh());
        Livewire::test(ListUsers::class)
            ->assertTableActionVisible('quitarBloqueo', $bloqueada)
            ->callTableAction('quitarBloqueo', $bloqueada)
            ->assertNotified('Bloqueo quitado');

        $this->assertNull(BloqueoCuentas::hasta('caja@ejemplo.invalid'));

        // Y una cuenta sin bloqueo no tiene el botón
        Livewire::test(ListUsers::class)->assertTableActionHidden('quitarBloqueo', $otroAdmin);
    }
}
