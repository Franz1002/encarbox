<?php

namespace Tests\Feature;

use App\Models\Acceso;
use App\Models\Vendedor;
use App\Services\EnlaceVendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * La página del vendedor como una app en su celular (27 de noviembre, a pedido de Franz): el manifiesto que abre en su
 * enlace, el aviso «Tenga su página a mano» y la línea del mensaje del enlace que se lo cuenta.
 */
class VendedorAppTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_manifiesto_abre_en_su_enlace_con_su_nombre(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        $respuesta = $this->get(route('vendedor.manifiesto', ['enlace' => $vendedor->enlace]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));

        $manifiesto = $respuesta->json();
        // Su nombre: entero en la ventana de instalar, y corto debajo del ícono
        $this->assertSame('Tienda Sol · Encarbox', $manifiesto['name']);
        $this->assertSame('Tienda Sol', $manifiesto['short_name']);
        // Abre en su página y solo dentro de ella: el panel y el sitio quedan afuera
        $this->assertSame($vendedor->url(), $manifiesto['start_url']);
        $this->assertSame($vendedor->url(), $manifiesto['scope']);
        $this->assertSame($vendedor->url(), $manifiesto['id']);
        $this->assertSame('standalone', $manifiesto['display']);
        // Los íconos que pide el navegador para instalarla: de 192 y de 512
        $this->assertSame(['192x192', '512x512', '512x512'], array_column($manifiesto['icons'], 'sizes'));
        foreach ($manifiesto['icons'] as $icono) {
            $this->assertFileExists(public_path(parse_url($icono['src'], PHP_URL_PATH)));
        }
        // Pedirlo no es abrir la página: no va al registro de accesos
        $this->assertSame(0, Acceso::count());
    }

    public function test_el_nombre_debajo_del_icono_va_corto_palabra_por_palabra(): void
    {
        $nombre = fn (string $nombre) => EnlaceVendedor::nombreDeLaApp(new Vendedor(['nombre' => $nombre]));

        // Hasta 12 letras, palabra por palabra: una tienda queda entera y una persona, con su primer nombre
        $this->assertSame(['nombre' => 'Tienda Sol · Encarbox', 'corto' => 'Tienda Sol'], $nombre('Tienda Sol'));
        $this->assertSame(['nombre' => 'María Fernández · Encarbox', 'corto' => 'María'], $nombre('María Fernández'));
        $this->assertSame('Ana Paz', $nombre('Ana Paz Rojas')['corto']);
        $this->assertSame('Moda Bella', $nombre('  Moda   Bella  ')['corto']);
        // Una primera palabra que sola no entra va entera: Android la corta con puntos
        $this->assertSame('Distribuidora', $nombre('Distribuidora Andina')['corto']);
        // Sin un nombre que sirva, «Encarbox»
        $this->assertSame(['nombre' => 'Encarbox', 'corto' => 'Encarbox'], $nombre('Sin nombre'));
        $this->assertSame(['nombre' => 'Encarbox', 'corto' => 'Encarbox'], $nombre(''));
    }

    public function test_un_enlace_que_no_existe_no_tiene_manifiesto_y_se_anota(): void
    {
        $this->get('/v/' . str_repeat('A', 20) . '/manifiesto')->assertNotFound();

        $this->assertSame('vendedor_fallido', Acceso::sole()->tipo);
    }

    public function test_la_pagina_lleva_el_manifiesto_y_el_aviso_para_instalarla(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        $html = (string) $this->get('/v/' . $vendedor->enlace)->assertOk()->getContent();

        $this->assertStringContainsString('<link rel="manifest" href="' . route('vendedor.manifiesto', ['enlace' => $vendedor->enlace]) . '">', $html);
        $this->assertStringContainsString("addEventListener('beforeinstallprompt'", $html);
        $this->assertStringContainsString('js/vendedor-instalar.js', $html);
        // En iPhone, el nombre debajo del ícono sale de aquí
        $this->assertStringContainsString('<meta name="apple-mobile-web-app-title" content="Tienda Sol">', $html);

        // El aviso va escondido (lo muestra el guion, solo en un celular), con el service worker y su alcance, /v/
        $this->assertMatchesRegularExpression('#<section class="ven-instalar" data-instalar hidden[^>]*data-sw="' . preg_quote(asset('sw-vendedor.js'), '#') . '" data-alcance="' . preg_quote(url('/v'), '#') . '/"#', $html);
        $this->assertStringContainsString('Tenga su página a mano', $html);
        $this->assertStringContainsString('Toque el botón Compartir del navegador y elija «Agregar a inicio».', $html);
        $this->assertFileExists(public_path('sw-vendedor.js'));

        // Un enlace que no existe no se instala
        $html = (string) $this->get('/v/' . str_repeat('B', 20))->assertNotFound()->getContent();
        $this->assertStringNotContainsString('rel="manifest"', $html);
        $this->assertStringNotContainsString('data-instalar', $html);
    }

    public function test_el_service_worker_solo_atiende_al_abrir_la_pagina(): void
    {
        $guion = (string) file_get_contents(public_path('sw-vendedor.js'));

        // No guarda nada (su página siempre es la de ahora) y no se mete con lo que se envía
        $this->assertStringNotContainsString('caches.', $guion);
        $this->assertStringContainsString("pedido.mode !== 'navigate' || pedido.method !== 'GET'", $guion);
        // Sin conexión, el aviso de «usted»
        $this->assertStringContainsString('No pudimos abrir su página. Revise los datos o el Wi-Fi de su celular', $guion);
    }

    public function test_el_mensaje_del_enlace_cuenta_que_se_puede_instalar(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        $this->assertStringContainsString(
            $vendedor->url() . ' Puede tener su página en el celular como una app: al abrirla, toque «Instalar». Es solo para usted',
            EnlaceVendedor::mensaje($vendedor),
        );
    }
}
