<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Vendedor;
use App\Services\SimuladorVendedora;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * La página de una vendedora, de ejemplo, para grabar videos (22 de diciembre, a pedido de Franz): la de verdad, con
 * datos inventados, sin guardar nada y solo para el personal.
 */
class SimuladorVendedoraTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-23 08:30', 'America/La_Paz'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_solo_para_administradores_y_caja(): void
    {
        foreach (['/simulador/vendedora', '/simulador/vendedora/paquete/ENB-R7E2GX', '/simulador/vendedora/buscar?q=luis'] as $ruta) {
            $this->get($ruta)->assertRedirect(route('filament.admin.auth.login'));
        }

        $this->actingAs($this->usuario('repartidor'));
        foreach (['/simulador/vendedora', '/simulador/vendedora/buscar?q=luis'] as $ruta) {
            $this->get($ruta)->assertForbidden();
        }
        $this->get('/simulador/vendedora/paquete/ENB-R7E2GX', ['X-Requested-With' => 'XMLHttpRequest'])->assertForbidden();

        $this->actingAs($this->usuario('cajero'))->get('/simulador/vendedora')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/robots.txt')->assertSee('Disallow: /simulador');
    }

    public function test_muestra_los_entregados_los_de_la_oficina_y_el_aviso_de_los_siete_dias(): void
    {
        $html = (string) $this->actingAs($this->usuario('admin'))->get('/simulador/vendedora')->assertOk()
            ->assertSee(SimuladorVendedora::TIENDA)
            ->assertSee('Lleva 7 días: puede recordarle a su cliente que lo recoja.')
            ->assertSee('tienda-ejemplo.webp', false)
            // Ni la franja de la demo, ni invitaciones encima, ni el contador de visitas
            ->assertDontSee('eb-demo-franja', false)
            ->assertDontSee('data-avisos-boton', false)
            ->assertDontSee('js/visitas-sitio.js', false)
            // Las direcciones llevan al simulador y no a la página de alguien
            ->assertDontSee('/v/' . SimuladorVendedora::ENLACE, false)
            ->assertSee(route('simulador.vendedora.paquete', 'ENB-R7E2GX'), false)
            ->assertSee(route('simulador.vendedora.buscar'), false)
            ->getContent();

        foreach (['entregado' => 6, 'oficina' => 3, 'domicilio' => 2] as $filtro => $cuantos) {
            $this->assertSame($cuantos, preg_match_all('/<li class="ven-paquete [^"]*" data-filtro="' . $filtro . '"/', $html), $filtro);
        }
    }

    public function test_un_paquete_y_el_buscador_responden_como_en_la_de_verdad(): void
    {
        $this->actingAs($this->usuario('admin'));

        $this->get('/simulador/vendedora/paquete/ENB-R7E2GX', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertSee(['Luis Vargas', 'Mochila escolar', 'Lo recibimos', 'Le avisamos a su cliente', 'Recordarle a mi cliente']);
        $this->get('/simulador/vendedora/paquete/ENB-R7E2GX')->assertRedirect(route('simulador.vendedora'));
        $this->get('/simulador/vendedora/paquete/ENB-ZZZZZZ')->assertNotFound();

        $this->get('/simulador/vendedora/buscar?q=MOCHILA')->assertOk()->assertSee('1 paquete encontrado')->assertSee('Luis Vargas');
        $this->get('/simulador/vendedora/buscar?q=m')->assertNoContent();
    }

    public function test_no_guarda_nada(): void
    {
        $this->actingAs($this->usuario('admin'));
        $this->get('/simulador/vendedora')->assertOk();
        $this->get('/simulador/vendedora/paquete/ENB-H8C3WN', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();

        $this->assertSame([0, 0], [Package::query()->count(), Vendedor::query()->count()]);
        $this->assertDatabaseCount('accesos', 0);
    }

    public function test_a_cualquier_hora_nada_pasa_en_el_futuro(): void
    {
        foreach (['2026-12-23 00:10', '2027-01-01 07:00', '2026-12-31 23:50'] as $hora) {
            Carbon::setTestNow(Carbon::parse($hora, 'America/La_Paz'));

            foreach (SimuladorVendedora::paquetes() as $p) {
                $this->assertTrue($p->created_at->isPast(), "{$hora} {$p->codigo}");
                $this->assertTrue($p->fecha_entrega === null || $p->fecha_entrega->isPast(), "{$hora} {$p->codigo}");
            }
        }
    }

    public function test_lleva_los_adornos_de_navidad_y_se_pueden_quitar(): void
    {
        config(['encarbox.fiestas' => (require config_path('encarbox.php'))['fiestas']]);
        $this->actingAs($this->usuario('admin'));

        $this->get('/simulador/vendedora')->assertSee('fiesta-luces', false)->assertSee('Felices fiestas le desea Encarbox');
        $this->get('/simulador/vendedora?sin-fiesta')->assertDontSee('fiesta-luces', false);

        Carbon::setTestNow('2027-01-05 10:00');
        $this->get('/simulador/vendedora')->assertDontSee('fiesta-luces', false);
    }
}
