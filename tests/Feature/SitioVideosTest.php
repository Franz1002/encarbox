<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Los videos del sitio (28 de noviembre): «Cómo llegar», con el horario nuevo, y el de cómo viaja un paquete
 * («operacion»), en el inicio y arriba de la página de Vendedores. Quietos hasta que alguien los toca, con su portada y
 * con ?v= para que un video cambiado no quede viejo en el navegador.
 */
class SitioVideosTest extends TestCase
{
    use RefreshDatabase;

    public function test_los_archivos_estan_y_son_livianos(): void
    {
        foreach (['video/como-llegar.mp4', 'video/operacion.mp4', 'img/sitio/video-como-llegar.webp', 'img/sitio/video-operacion.webp'] as $archivo) {
            $this->assertFileExists(public_path($archivo));
        }

        // Para la web, menos de 8 MB cada uno: se bajan recién al tocarlos, pero en un celular con datos pesan
        $this->assertLessThan(8 * 1024 * 1024, filesize(public_path('video/como-llegar.mp4')));
        $this->assertLessThan(8 * 1024 * 1024, filesize(public_path('video/operacion.mp4')));
    }

    public function test_el_inicio_tiene_los_dos_videos_quietos_y_con_version(): void
    {
        $html = $this->get(route('inicio'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#video/como-llegar\.mp4\?v=\d+#', $html);
        $this->assertMatchesRegularExpression('#video/operacion\.mp4\?v=\d+#', $html);
        $this->assertMatchesRegularExpression('#img/sitio/video-operacion\.webp\?v=\d+#', $html);
        $this->assertSame(2, substr_count($html, 'preload="none"'));
        $this->assertStringContainsString('El camino desde el Correo, en medio minuto.', $html);
    }

    public function test_vendedores_abre_con_el_video_de_operacion(): void
    {
        $this->get(route('vendedores'))
            ->assertOk()
            ->assertSee('video/operacion.mp4', false)
            ->assertSee('Así viaja un paquete, de tu tienda a la puerta de tu cliente.');

        $this->get(route('como-llegar'))->assertOk()->assertSee('video/como-llegar.mp4', false);
    }
}
