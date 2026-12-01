<?php

namespace Tests\Feature;

use App\Models\Promocion;
use App\Services\PantallaMostrador;
use App\Services\Promociones;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * La pantalla de la tablet del mostrador (1 de diciembre, a pedido de Franz): encarbox.org/mostrador. Pasa sola, con
 * el domicilio (los precios de la promoción encendida), cómo pedirlo, las redes, el video, para vendedores y la reseña.
 * Sin sesión ni datos de nadie, sin buscadores y fuera del contador de visitas.
 */
class PantallaMostradorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'encarbox.sitio.redes' => ['Instagram' => '', 'Facebook' => 'https://www.facebook.com/encarbox', 'TikTok' => 'https://www.tiktok.com/@encarbox'],
            'encarbox.sitio.resenas_google' => 'https://g.page/r/ejemplo/review',
        ]);
    }

    /** Los tipos de las pantallas, en el orden en que pasan. */
    private function tipos(): array
    {
        return array_column(PantallaMostrador::diapositivas(), 'tipo');
    }

    private function promocion(string $tipo, float $valor): Promocion
    {
        $promocion = Promocion::create(['nombre' => 'Diciembre', 'tipo' => $tipo, 'valor' => $valor, 'mensaje' => 'Hola, {nombre}.']);
        Promociones::encender($promocion, $this->usuario('admin'));

        return $promocion;
    }

    public function test_abre_sin_sesion_sin_buscadores_ni_contador_de_visitas(): void
    {
        $this->get('/mostrador')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false)
            ->assertSee(route('mostrador.manifiesto'), false)
            ->assertSee('Se lo llevamos')
            // Es la tablet, no un visitante: no lleva el contador de visitas
            ->assertDontSee('js/visitas-sitio.js', false);

        $this->assertStringContainsString('no-store', (string) $this->get('/mostrador')->headers->get('Cache-Control'));
        $this->get('/robots.txt')->assertSee('Disallow: /mostrador');
        $this->get('/sitemap.xml')->assertDontSee('mostrador');
    }

    public function test_las_pantallas_en_orden(): void
    {
        $this->assertSame(['domicilio', 'como', 'redes', 'video', 'vendedores', 'resena'], $this->tipos());

        // Las de un QR, 15 segundos; las otras, 12; el video, de a 15 por vuelta
        $this->assertSame([12, 15, 15, 15, 15, 15], array_column(PantallaMostrador::diapositivas(), 'segundos'));
    }

    public function test_sin_promocion_muestra_los_precios_de_siempre(): void
    {
        $domicilio = PantallaMostrador::diapositivas()[0];

        $this->assertFalse($domicilio['promocion']);
        $this->assertSame(
            [['Hasta 4 km', 15.0, 15.0], ['De 4 a 8 km', 20.0, 20.0], ['De 8 a 12 km', 25.0, 25.0]],
            array_map(fn (array $t): array => [$t['nombre'], $t['normal'], $t['precio']], $domicilio['tramos']),
        );

        $this->get('/mostrador')
            ->assertSee('Entrega a domicilio')
            ->assertDontSee('Promoción')
            ->assertDontSee('<s class="mo-precio__antes">', false)
            ->assertSee('Más el almacenaje de su paquete.');
    }

    public function test_con_la_promocion_encendida_muestra_sus_precios_y_tacha_los_de_siempre(): void
    {
        // La que pidió Franz: Bs 5 menos en cada tramo, 10, 15 y 20
        $this->promocion('monto', 5);

        $domicilio = PantallaMostrador::diapositivas()[0];
        $this->assertTrue($domicilio['promocion']);
        $this->assertSame([10.0, 15.0, 20.0], array_column($domicilio['tramos'], 'precio'));

        $this->get('/mostrador')
            ->assertSee('Promoción')
            ->assertSeeInOrder(['Hasta 4 km', 'Bs 15', '<small>Bs</small>10', 'De 4 a 8 km', 'Bs 20', '<small>Bs</small>15', 'De 8 a 12 km', 'Bs 25', '<small>Bs</small>20'], false)
            ->assertSee('Más el almacenaje de su paquete.');
    }

    public function test_una_promocion_que_no_baja_nada_no_se_anuncia(): void
    {
        // Un precio fijo más alto que todos los tramos deja los de siempre (Promociones::precio)
        $this->promocion('precio', 40);

        $this->assertFalse(PantallaMostrador::diapositivas()[0]['promocion']);
        $this->get('/mostrador')->assertDontSee('Promoción');
    }

    public function test_las_redes_y_la_resena_salen_de_la_configuracion(): void
    {
        $this->get('/mostrador')
            ->assertSee('Encarbox en <em>TikTok</em>', false)
            ->assertSee('@encarbox')
            ->assertSee('También en Facebook.')
            ->assertSee('Reseña en Google');

        $redes = collect(PantallaMostrador::diapositivas())->firstWhere('tipo', 'redes');
        $this->assertSame(PantallaMostrador::qr('https://www.tiktok.com/@encarbox'), $redes['qr']);

        // Sin TikTok, la que haya; sin ninguna, ni la reseña, esas pantallas no salen
        config(['encarbox.sitio.redes.TikTok' => '']);
        $this->assertSame('Facebook', collect(PantallaMostrador::diapositivas())->firstWhere('tipo', 'redes')['red']);

        config(['encarbox.sitio.redes.Facebook' => '', 'encarbox.sitio.resenas_google' => '']);
        $this->assertSame(['domicilio', 'como', 'video', 'vendedores'], $this->tipos());
    }

    public function test_el_qr_para_vendedores_lleva_la_etiqueta_de_la_tablet(): void
    {
        $vendedores = collect(PantallaMostrador::diapositivas())->firstWhere('tipo', 'vendedores');

        $this->assertSame(PantallaMostrador::qr(route('vendedores') . '?utm_source=mostrador'), $vendedores['qr']);
        $this->assertStringStartsWith('<svg', $vendedores['qr']);
        $this->assertSame(10, $vendedores['recojo_desde']);
    }

    public function test_cambia_de_version_cuando_cambia_lo_que_muestra(): void
    {
        $antes = $this->getJson('/mostrador/version')->assertOk()->json('version');
        $this->assertSame($antes, PantallaMostrador::version());

        $this->promocion('monto', 5);

        $this->assertNotSame($antes, $this->getJson('/mostrador/version')->json('version'));
    }

    public function test_el_manifiesto_la_abre_en_pantalla_completa(): void
    {
        $this->get('/mostrador/manifiesto')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json')
            ->assertJson([
                'start_url' => '/mostrador',
                'scope' => '/mostrador',
                'display' => 'fullscreen',
                'background_color' => '#001147',
            ])
            ->assertJsonCount(3, 'icons');
    }

    public function test_sin_datos_de_clientes(): void
    {
        $this->paquete(['destinatario_nombre' => 'Destinataria Secreta Prueba', 'destinatario_telefono' => '+59171234567']);

        $this->get('/mostrador')
            ->assertOk()
            ->assertDontSee('Destinataria Secreta Prueba')
            ->assertDontSee('71234567');
    }
}
