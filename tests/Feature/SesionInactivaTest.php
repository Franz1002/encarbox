<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\IniciarSesion;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\MiRuta;
use App\Services\SesionInactiva;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * La sesión se cierra a las 2 horas sin uso (hasta el 3 de diciembre, a los 30 minutos), salvo la de quien está en ruta (App\Services\SesionInactiva).
 * La página lo pide a las 2 horas (public/js/sesion-inactiva.js, probado en el navegador); el servidor lo hace
 * igual a las 2 horas y 2 minutos si la página no lo hizo.
 */
class SesionInactivaTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'encarbox.ultimo_uso';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-17 20:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function hace(int $minutos): int
    {
        return now()->subMinutes($minutos)->getTimestamp();
    }

    /** Un repartidor con un domicilio en camino. */
    private function repartidorEnRuta()
    {
        $repartidor = $this->usuario('repartidor');
        $this->paquete([], [
            'domicilio' => true,
            'domicilio_estado' => 'en_ruta',
            'domicilio_pagado_at' => now(),
            'domicilio_repartidor_id' => $repartidor->id,
        ]);

        return $repartidor;
    }

    public function test_la_pagina_pide_cerrar_la_sesion_y_se_cierra(): void
    {
        $this->actingAs($this->usuario('cajero'))
            ->postJson(route('filament.admin.sesion.inactiva'))
            ->assertOk()
            ->assertJson(['seguir' => false, 'inicio' => SesionInactiva::urlInicio()]);

        $this->assertGuest();
    }

    public function test_en_ruta_no_se_cierra(): void
    {
        $this->actingAs($this->repartidorEnRuta())
            ->postJson(route('filament.admin.sesion.inactiva'))
            ->assertOk()
            ->assertJson(['seguir' => true]);

        $this->assertAuthenticated();
    }

    public function test_el_servidor_la_cierra_igual_a_las_2_horas_y_2_minutos(): void
    {
        $caja = $this->usuario('cajero');

        // A la media hora, como antes del 3 de diciembre, y a las 2 horas y 1 minuto, todavía no (la página cierra a las 2 horas, con su aviso)
        $this->actingAs($caja)->withSession([self::CLAVE => $this->hace(31)])->get(Dashboard::getUrl())->assertOk();
        $this->actingAs($caja)->withSession([self::CLAVE => $this->hace(121)])->get(Dashboard::getUrl())->assertOk();

        $this->actingAs($caja)->withSession([self::CLAVE => $this->hace(123)])
            ->get(Dashboard::getUrl())
            ->assertRedirect(SesionInactiva::urlInicio());
        $this->assertGuest();
    }

    public function test_al_repartidor_en_ruta_el_servidor_tampoco_se_la_cierra(): void
    {
        $this->actingAs($this->repartidorEnRuta())
            ->withSession([self::CLAVE => $this->hace(300)])
            ->get(MiRuta::getUrl())
            ->assertOk();

        $this->assertAuthenticated();
    }

    public function test_lo_que_se_pide_solo_no_cuenta_como_uso(): void
    {
        $this->actingAs($this->usuario('admin'))->withSession([self::CLAVE => $this->hace(20)]);

        // El conteo de cargas del mapa (lo pide la página sola) no es uso
        $this->postJson(route('filament.admin.mapa.carga'))->assertOk();
        $this->assertSame($this->hace(20), session(self::CLAVE));

        // Tocar algo (lo avisa la página) sí, y abrir una página también
        $this->postJson(route('filament.admin.sesion.uso'))->assertOk();
        $this->assertSame(now()->getTimestamp(), session(self::CLAVE));

        Carbon::setTestNow(now()->addMinutes(10));
        $this->get(Dashboard::getUrl())->assertOk();
        $this->assertSame(now()->getTimestamp(), session(self::CLAVE));
    }

    public function test_un_recordarme_de_antes_pide_la_contrasena(): void
    {
        // Antes del 17 de noviembre el inicio de sesión tenía "Recordarme": esa cookie ya no abre la sesión sola
        $usuario = $this->usuario('cajero', ['remember_token' => Str::random(60)]);
        $cookie = 'remember_web_' . sha1(SessionGuard::class);

        $this->withCookie($cookie, $usuario->id . '|' . $usuario->remember_token . '|' . $usuario->getAuthPassword())
            ->get(Dashboard::getUrl())
            ->assertRedirect(SesionInactiva::urlInicio());

        $this->assertGuest();
    }

    public function test_el_inicio_dice_por_que_se_cerro_y_no_tiene_recordarme(): void
    {
        Livewire::withQueryParams(['inactiva' => 1])
            ->test(IniciarSesion::class)
            ->assertNotified('Tu sesión se cerró');

        Livewire::test(IniciarSesion::class)->assertFormFieldDoesNotExist('remember');
    }
}
