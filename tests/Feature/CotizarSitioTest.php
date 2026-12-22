<?php

namespace Tests\Feature;

use App\Models\Promocion;
use App\Services\CotizarDomicilio;
use App\Services\Promociones;
use App\Services\TarifaDomicilio;
use App\Services\UsoMapas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * «¿Cuánto cuesta llevarlo a mi casa?» en Tarifas (22 de diciembre, a pedido de Franz): el precio sale del mapa y de lo
 * que haya en el panel, no guarda el lugar y no gasta las rutas de los clientes. App\Services\CotizarDomicilio.
 */
class CotizarSitioTest extends TestCase
{
    use RefreshDatabase;

    private float $metros = 4321.4;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openrouteservice.key' => 'clave-de-prueba', 'services.openrouteservice.url' => null]);
        // «_p~iF~ps|U_ulLnnqC» es el ejemplo de Google: basta para saber que el dibujo llega a la página
        Http::fake(['api.heigit.org/*' => fn () => Http::response(['routes' => [['summary' => ['distance' => $this->metros, 'duration' => 600], 'geometry' => '_p~iF~ps|U_ulLnnqC']]])]);
    }

    private function cotizar(float|string $lat = -17.40, float|string $lng = -66.16)
    {
        return $this->postJson('/tarifas/cotizar', ['lat' => $lat, 'lng' => $lng]);
    }

    public function test_el_precio_sale_de_la_distancia_por_calle_mas_el_almacenaje(): void
    {
        // 4,3 km: el tramo de 4 a 8, Bs 20, y Bs 3 de un paquete pequeño
        $r = $this->cotizar()->assertOk()->assertJson(['zona' => 'ok', 'texto' => 'Bs 23', 'por_calle' => true, 'promocion' => null]);
        $this->assertNotEmpty($r->json('recorrido'));
    }

    public function test_si_cambian_los_precios_en_el_panel_cambia_el_sitio(): void
    {
        $this->get('/tarifas')->assertSee('Entrega a domicilio desde Bs 18.');

        TarifaDomicilio::guardar(['tramos' => [['hasta_km' => 4, 'precio' => 17], ['hasta_km' => 8, 'precio' => 22.5]], 'fuera_de_zona' => 'coordinar', 'factor_calle' => 1.3]);

        $this->cotizar()->assertJson(['texto' => 'Bs 25.50']);

        foreach (['/', '/tarifas', '/servicios', '/vendedores', '/como-funciona'] as $ruta) {
            $this->get($ruta)->assertOk()->assertSee('Bs 20')->assertDontSee('Bs 18');
        }
    }

    public function test_la_promocion_encendida_baja_el_precio(): void
    {
        $promocion = Promocion::create(['nombre' => 'Fiestas', 'tipo' => 'monto', 'valor' => 5, 'mensaje' => 'Hola, {nombre}.']);
        Promociones::encender($promocion);

        $this->cotizar()->assertJson(['texto' => 'Bs 18', 'promocion' => 'Fiestas']);
    }

    public function test_lo_lejano_y_lo_de_afuera_no_tienen_precio(): void
    {
        $this->metros = 15000;
        $this->cotizar()->assertJson(['zona' => 'lejos', 'texto' => null, 'coordinar' => true]);

        TarifaDomicilio::guardar(['fuera_de_zona' => 'sin_cobertura'] + TarifaDomicilio::INICIAL);
        $this->cotizar()->assertJson(['zona' => 'lejos', 'coordinar' => false]);

        $this->cotizar(-16.5, -68.15)->assertOk()->assertJson(['zona' => 'fuera', 'texto' => null]);
        $this->cotizar('casa', '')->assertStatus(422);
    }

    public function test_no_guarda_el_lugar_y_pide_la_ruta_redondeada(): void
    {
        $this->cotizar(-17.4012345, -66.1654321)->assertOk();

        $this->assertDatabaseCount('distancias_calle', 0);
        Http::assertSent(fn ($p): bool => $p['coordinates'][1] === [-66.1654, -17.4012]);

        // El mismo lugar otra vez no gasta otra ruta
        $this->cotizar(-17.4012349, -66.1654322)->assertOk();
        Http::assertSentCount(1);
    }

    public function test_no_gasta_las_rutas_de_los_clientes(): void
    {
        UsoMapas::sumar(UsoMapas::RUTAS, CotizarDomicilio::RUTAS_DEL_DIA_PARA_EL_SITIO);

        // Un precio aproximado, con la línea recta por el factor de calle, y ninguna ruta pedida
        $this->cotizar()->assertOk()->assertJson(['zona' => 'ok', 'por_calle' => false, 'recorrido' => []]);
        Http::assertNothingSent();
    }

    public function test_muchas_en_un_minuto_pasan_a_aproximadas(): void
    {
        for ($i = 0; $i < CotizarDomicilio::RUTAS_POR_MINUTO_DEL_SITIO; $i++) {
            $this->assertTrue(CotizarDomicilio::paraElSitio(-17.40 - $i / 1000, -66.16)['por_calle']);
        }

        $this->assertFalse(CotizarDomicilio::paraElSitio(-17.45, -66.16)['por_calle']);
        Http::assertSentCount(CotizarDomicilio::RUTAS_POR_MINUTO_DEL_SITIO);
    }

    public function test_un_mismo_visitante_tiene_un_limite(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->cotizar()->assertOk();
        }

        $this->cotizar()->assertStatus(429);
    }

    public function test_el_inicio_lleva_al_mapa(): void
    {
        $this->get('/')->assertSee(route('tarifas') . '#cotizar', false)->assertDontSee('cotizar-sitio.js', false);
        $this->get('/tarifas')->assertSee('id="cotizar"', false)->assertSee('cotizar-sitio.js', false);
    }
}
