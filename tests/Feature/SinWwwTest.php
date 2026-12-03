<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Una sola dirección para Google (3 de diciembre, a pedido de Franz, por el aviso de Search Console
 * «Duplicada: Google ha elegido una versión canónica diferente a la del usuario» con https://www.encarbox.org/):
 * https://www. lleva a la de sin www., y cada página dice que la buena es la de APP_URL.
 */
class SinWwwTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://encarbox.org']);
    }

    public function test_www_lleva_a_la_direccion_sin_www_con_el_camino_y_lo_de_despues(): void
    {
        $this->get('https://www.encarbox.org/')
            ->assertStatus(301)
            ->assertRedirect('https://encarbox.org/');

        $this->get('https://www.encarbox.org/seguimiento?paquete=ENB-K3A7UV')
            ->assertStatus(301)
            ->assertRedirect('https://encarbox.org/seguimiento?paquete=ENB-K3A7UV')
            // La redirección también lleva las cabeceras de seguridad
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // También lo que no existe: Google lo ve en la buena
        $this->get('https://www.encarbox.org/no-existe')->assertStatus(301);
    }

    public function test_lo_que_manda_datos_por_www_no_se_redirige(): void
    {
        // Meta, la impresora de la oficina o un formulario perderían lo que mandan al seguir una redirección
        $this->post('https://www.encarbox.org/webhook/whatsapp', [])->assertStatus(401);
    }

    public function test_otros_nombres_no_se_tocan(): void
    {
        $this->get('https://encarbox.org/servicios')->assertOk();
        $this->get('https://demo.encarbox.org/servicios')->assertOk();
        $this->get('http://localhost/servicios')->assertOk();

        // Si APP_URL fuera con www., no hace nada
        config(['app.url' => 'https://www.encarbox.org']);
        $this->get('https://www.encarbox.org/servicios')->assertOk();
    }

    public function test_la_pagina_dice_la_direccion_de_app_url_aunque_se_entre_por_otro_nombre(): void
    {
        $this->get('http://localhost/servicios')
            ->assertOk()
            ->assertSee('<link rel="canonical" href="https://encarbox.org/servicios">', false)
            ->assertSee('<meta property="og:url" content="https://encarbox.org/servicios">', false);

        $this->get('http://localhost/')
            ->assertOk()
            ->assertSee('<link rel="canonical" href="https://encarbox.org">', false);
    }
}
