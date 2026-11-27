<?php

namespace Tests\Feature;

use App\Http\Controllers\BuscadoresController;
use App\Models\Vendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * «Aparecer en Google» (27 de noviembre, a pedido de Franz): el robots.txt y el mapa del sitio los arma el sistema, cada
 * página lleva su título y su descripción con lo que busca la gente, y la ficha del negocio va por dentro. La demo, cerrada.
 */
class BuscadoresTest extends TestCase
{
    use RefreshDatabase;

    public function test_robots_cierra_lo_privado_y_dice_donde_esta_el_mapa(): void
    {
        // Un archivo en public/ taparía la ruta: el servidor lo sirve antes de llegar al sistema
        $this->assertFileDoesNotExist(public_path('robots.txt'));

        $texto = $this->get('/robots.txt')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->getContent();

        foreach (['/admin', '/v/', '/seguimiento/', '/api/', '/webhook/'] as $ruta) {
            $this->assertStringContainsString("Disallow: {$ruta}\n", $texto);
        }

        $this->assertStringNotContainsString("Disallow: /\n", $texto);
        $this->assertStringContainsString('Sitemap: ' . route('sitemap'), $texto);
    }

    public function test_la_demo_queda_cerrada_entera(): void
    {
        config(['encarbox.demo' => true]);

        $this->get('/robots.txt')->assertOk()->assertSee("User-agent: *\nDisallow: /", false)->assertDontSee('Sitemap');
        $this->get('/sitemap.xml')->assertNotFound();
    }

    public function test_el_mapa_del_sitio_lleva_las_paginas_publicas_y_nada_privado(): void
    {
        $xml = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->getContent();
        $mapa = simplexml_load_string($xml);

        $this->assertNotFalse($mapa);
        $direcciones = [];

        foreach ($mapa->url as $url) {
            $direcciones[] = (string) $url->loc;
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $url->lastmod);
        }

        $this->assertSame(array_map(fn (string $ruta): string => route($ruta), array_keys(BuscadoresController::PAGINAS)), $direcciones);
        $this->assertStringNotContainsString('/admin', $xml);
        $this->assertStringNotContainsString('/v/', $xml);
    }

    public function test_cada_pagina_dice_lo_que_busca_la_gente(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('<title>Encarbox: encomiendas y entregas a domicilio en Cochabamba</title>', false)
            ->assertSee('Encomiendas y entregas en Cochabamba');

        $paginas = [
            'servicios' => ['Encomiendas, almacenaje y entregas en Cochabamba | Encarbox', 'Encomiendas, almacenaje y entregas a domicilio en Cochabamba'],
            'vendedores' => ['Entregas y almacén para tiendas en línea | Encarbox', 'Entregas y almacén para tiendas en línea en Cochabamba'],
            'como-funciona' => ['Cómo dejar y recoger una encomienda | Encarbox Cochabamba', 'Dejar, guardar y recoger una encomienda en Cochabamba'],
            'tarifas' => ['Tarifas de almacenaje y entrega a domicilio | Encarbox', 'Almacenaje de encomiendas y entrega a domicilio en Cochabamba'],
            'como-llegar' => ['Cómo llegar a Encarbox, calle Colombia #235, Cochabamba', 'A nuestra oficina de encomiendas, en el centro de Cochabamba'],
        ];

        foreach ($paginas as $ruta => [$titulo, $debajo]) {
            $html = $this->get(route($ruta))->assertOk()->assertHeaderMissing('X-Robots-Tag')->getContent();

            $this->assertStringContainsString('<title>' . e($titulo) . '</title>', $html, $ruta);
            // La línea de debajo del título va dentro del <h1>
            $this->assertMatchesRegularExpression('#<h1>[^<]*<span class="cabeza__sub">' . preg_quote(e($debajo), '#') . '</span></h1>#u', $html, $ruta);
            $this->assertMatchesRegularExpression('#<meta name="description" content="[^"]{60,160}">#u', $html, $ruta);
        }

        // La descripción de las tarifas sale de los precios de verdad
        $this->get(route('tarifas'))->assertSee('desde Bs 3 cada 7 días', false)->assertSee('Entrega a domicilio desde Bs 18', false);
    }

    public function test_la_ficha_del_negocio_lleva_sus_servicios_y_el_inicio_el_nombre_del_sitio(): void
    {
        $fichas = $this->fichas($this->get('/')->getContent());

        $negocio = collect($fichas)->firstWhere('@type', 'LocalBusiness');
        $this->assertSame('Encarbox', $negocio['name']);
        $this->assertSame('Cochabamba', $negocio['areaServed']['name']);
        $this->assertSame(['Custodia y almacenaje de encomiendas', 'Entrega a domicilio en Cochabamba', 'Recojo y entregas para tiendas en línea'],
            array_column(array_column($negocio['hasOfferCatalog']['itemListElement'], 'itemOffered'), 'name'));
        $this->assertSame(18, $negocio['hasOfferCatalog']['itemListElement'][1]['priceSpecification']['minPrice']);
        $this->assertSame(['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => 'Encarbox', 'url' => route('inicio')],
            collect($fichas)->firstWhere('@type', 'WebSite'));

        // El nombre del sitio, solo en el inicio
        $this->assertNull(collect($this->fichas($this->get(route('servicios'))->getContent()))->firstWhere('@type', 'WebSite'));
    }

    public function test_lo_privado_sigue_fuera_de_los_buscadores(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        // Sin la ficha del negocio, que lleva precios: esas páginas no muestran montos
        $this->get($vendedor->url())->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertDontSee('application/ld+json', false);
    }

    /** @return array<int, array<string, mixed>> lo de cada <script type="application/ld+json"> */
    private function fichas(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $partes);

        return array_map(fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $partes[1]);
    }
}
