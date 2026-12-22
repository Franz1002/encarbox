<?php

namespace Tests\Feature;

use App\Models\Vendedor;
use App\Services\RecojoGratis;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Desde cuántos pedidos el recojo es sin costo: 10, y una promoción por unos días, que vuelve sola a 10. */
class RecojoGratisTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['encarbox.sitio.recojo_promocion' => ['desde' => 5, 'hasta' => '2026-12-31', 'motivo' => 'Por Navidad']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Franz la quitó el 22 de diciembre: «se mantiene 10». */
    public function test_hoy_no_hay_ninguna_promocion_y_es_desde_diez(): void
    {
        $sitio = (require config_path('encarbox.php'))['sitio'];
        $this->assertSame([10, null], [$sitio['recojo_gratis_desde'], $sitio['recojo_promocion']]);
    }

    public function test_vuelve_sola_a_diez_en_hora_de_bolivia(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 23:59', 'America/La_Paz'));
        $this->assertSame(5, RecojoGratis::desde());
        $this->assertSame('Por Navidad, hasta el 31 de diciembre. Después, desde 10.', RecojoGratis::aclaracion());

        Carbon::setTestNow(Carbon::parse('2027-01-01 00:00', 'America/La_Paz'));
        $this->assertSame(10, RecojoGratis::desde());
        $this->assertNull(RecojoGratis::aclaracion());
    }

    public function test_el_sitio_y_la_app_dicen_lo_mismo(): void
    {
        $vendedor = Vendedor::create(['nombre' => 'Tienda Sol', 'telefono' => '+59170000099'])->fresh();
        $paginas = ['/', '/vendedores', '/tarifas', '/servicios', '/v/' . $vendedor->enlace];
        // «desde 10», «10 pedidos», «10 paquetes»: el número de siempre dicho como el de hoy
        $dice = fn (int $n): string => '/(sin costo desde|gratis desde|juntas|tienes|Con|Desde) ' . $n . ' (pedidos|paquetes)/i';

        Carbon::setTestNow('2026-12-23 10:00');
        foreach ($paginas as $ruta) {
            $html = (string) $this->get($ruta)->assertOk()->assertSee('Por Navidad, hasta el 31 de diciembre. Después, desde 10.')->getContent();
            $this->assertMatchesRegularExpression($dice(5), $html, $ruta);
            $this->assertDoesNotMatchRegularExpression($dice(10), $html, $ruta);
        }

        Carbon::setTestNow('2027-01-02 10:00');
        foreach ($paginas as $ruta) {
            $html = (string) $this->get($ruta)->assertOk()->assertDontSee('Por Navidad, hasta')->getContent();
            $this->assertMatchesRegularExpression($dice(10), $html, $ruta);
            $this->assertDoesNotMatchRegularExpression($dice(5), $html, $ruta);
        }
    }
}
