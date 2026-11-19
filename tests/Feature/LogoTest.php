<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El logo de Encarbox en el panel (el cubo verde de la app, con el nombre) y el ícono de la pestaña: en el panel, en el
 * sitio y el favicon.ico que el navegador pide solo (por ejemplo, con un PDF abierto en una pestaña).
 */
class LogoTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_inicio_de_sesion_lleva_el_logo_y_el_icono_de_la_pestana(): void
    {
        $this->get(route('filament.admin.auth.login'))
            ->assertOk()
            ->assertSee('class="eb-logo"', false)
            ->assertSee('img/pwa/icono-192.png', false)
            ->assertSee('Encarbox')
            ->assertSee('<link rel="icon" href="' . asset('img/pwa/icono-192.png'), false);
    }

    public function test_dentro_del_panel_tambien(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $this->get(EntregaPaquete::getUrl())
            ->assertOk()
            ->assertSee('class="eb-logo"', false)
            ->assertSee('img/pwa/icono-192.png', false)
            ->assertSee('<link rel="icon" href="' . asset('img/pwa/icono-192.png'), false);
    }

    public function test_el_sitio_lleva_el_mismo_icono(): void
    {
        $this->get(route('inicio'))
            ->assertOk()
            ->assertSee('<link rel="icon" type="image/png" href="' . asset('img/pwa/icono-192.png') . '">', false);
    }

    public function test_el_favicon_es_un_icono_de_verdad(): void
    {
        // Antes era un archivo vacío: una pestaña con un PDF (un comprobante, un ticket) quedaba sin ícono
        $ico = file_get_contents(public_path('favicon.ico'));

        // Cabecera de un .ico: 0, tipo 1 y cuántas imágenes trae; después, 16 bytes por imagen (el primero es el ancho)
        $this->assertSame("\x00\x00\x01\x00", substr($ico, 0, 4));
        $cuantas = unpack('v', substr($ico, 4, 2))[1];
        $anchos = [];
        for ($i = 0; $i < $cuantas; $i++) {
            $anchos[] = ord($ico[6 + 16 * $i]);
        }

        $this->assertContains(16, $anchos);
        $this->assertContains(32, $anchos);
    }
}
