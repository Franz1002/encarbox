<?php

namespace Tests\Feature;

use App\Http\Middleware\CabecerasSeguridad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Las cabeceras de seguridad que el navegador recibe con cada respuesta (mira CabecerasSeguridad). */
class CabecerasSeguridadTest extends TestCase
{
    use RefreshDatabase;

    public function test_las_paginas_llevan_sus_cabeceras(): void
    {
        foreach (['/', '/tarifas', '/admin/login'] as $ruta) {
            $this->get($ruta)
                ->assertOk()
                ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
                ->assertHeader('Permissions-Policy', CabecerasSeguridad::PERMISOS);
        }
    }

    public function test_el_panel_con_la_sesion_iniciada_tambien(): void
    {
        $this->actingAs($this->usuario('admin'));

        $this->get('/admin')
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Permissions-Policy', CabecerasSeguridad::PERMISOS);
    }

    public function test_con_https_el_navegador_queda_obligado_a_usarlo(): void
    {
        $this->get('https://localhost/')->assertHeader('Strict-Transport-Security', 'max-age=15552000');

        // Sin HTTPS (la laptop, la oficina con artisan serve) no se manda: el navegador la ignoraría
        $this->get('http://localhost/')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_lo_que_no_es_una_pagina_va_sin_lo_de_los_marcos(): void
    {
        // La verificación del webhook de Meta responde texto, no una página
        config(['services.whatsapp.verify_token' => 'verificar-prueba']);

        $this->get('/webhook/whatsapp?hub_mode=subscribe&hub_verify_token=verificar-prueba&hub_challenge=12345')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeaderMissing('X-Frame-Options')
            ->assertHeaderMissing('Permissions-Policy');
    }
}
