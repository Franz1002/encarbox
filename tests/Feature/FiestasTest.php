<?php

namespace Tests\Feature;

use App\Models\Vendedor;
use App\Services\MarcarUbicacion;
use App\Support\Fiestas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Los adornos de Navidad y Año Nuevo del sitio (22 de diciembre, a pedido de Franz): se encienden, cambian y se apagan
 * solos, y dónde va cada uno (1A y 2A).
 */
class FiestasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // TestCase las apaga para las demás pruebas: aquí van las de verdad
        config(['encarbox.fiestas' => (require config_path('encarbox.php'))['fiestas']]);
        Carbon::setTestNow('2026-12-23 10:00');
    }

    public function test_cambia_y_se_apaga_sola_en_hora_de_bolivia(): void
    {
        foreach ([
            '2026-12-21 23:59' => null,
            '2026-12-22 00:00' => 'navidad',
            '2026-12-26 23:59' => 'navidad',
            '2026-12-27 00:00' => 'ano-nuevo',
            '2027-01-04 23:59' => 'ano-nuevo',
            '2027-01-05 00:00' => null,
        ] as $hora => $fiesta) {
            Carbon::setTestNow(Carbon::parse($hora, 'America/La_Paz'));
            $this->assertSame($fiesta, Fiestas::hoy(), $hora);
        }
    }

    public function test_la_otra_se_puede_mirar_antes_pero_no_despues(): void
    {
        $this->get('/?fiesta=ano-nuevo')->assertOk()->assertSee('data-fiesta="ano-nuevo"', false)->assertSee('Feliz Año Nuevo 2027');
        // Algo que no existe, o una lista, no rompe la página
        $this->get('/?fiesta=carnaval')->assertOk()->assertSee('data-fiesta="navidad"', false);
        $this->get('/?fiesta[]=ano-nuevo')->assertOk()->assertSee('data-fiesta="navidad"', false);

        Carbon::setTestNow('2027-01-05 09:00');
        $this->get('/?fiesta=ano-nuevo')->assertOk()->assertDontSee('data-fiesta', false)->assertDontSee('fiestas.', false);
    }

    public function test_la_nieve_solo_en_el_inicio_y_las_luces_en_todo_el_sitio(): void
    {
        $this->get('/')->assertSee('js/fiestas.js', false)->assertSee('fiesta-luces', false)->assertSee('Felices fiestas te desea Encarbox');

        foreach (['/servicios', '/vendedores', '/como-funciona', '/tarifas', '/como-llegar'] as $ruta) {
            $this->get($ruta)->assertSee('fiesta-luces', false)->assertDontSee('js/fiestas.js', false)->assertDontSee('fiesta-saludo', false);
        }
    }

    public function test_los_clientes_y_las_vendedoras_ven_el_saludo_sin_la_nieve(): void
    {
        $this->get('/seguimiento')->assertSee('fiesta-luces', false)->assertSee('Felices fiestas le desea Encarbox')->assertDontSee('js/fiestas.js', false);

        $vendedor = Vendedor::create(['nombre' => 'Tienda de Prueba', 'telefono' => '59170000001']);
        $this->get('/v/' . $vendedor->fresh()->enlace)->assertOk()
            ->assertSee('fiesta-luces', false)->assertSee('Felices fiestas le desea Encarbox')->assertDontSee('js/fiestas.js', false);
    }

    public function test_donde_se_marca_la_entrega_y_se_paga_no_hay_adornos(): void
    {
        $paquete = $this->paquete(['destinatario_telefono' => '+59171234567'], ['domicilio' => true, 'domicilio_estado' => 'esperando_ubicacion']);

        $this->get(MarcarUbicacion::enlace($paquete))->assertOk()
            ->assertDontSee('data-fiesta', false)
            ->assertDontSee('fiesta-luces', false);
    }
}
