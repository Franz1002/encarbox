<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Vendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * «Dejar mi reseña en Google» (27 de noviembre, a pedido de Franz): en el seguimiento de un paquete ya entregado y en
 * la página del vendedor que ya tiene algo entregado. Nunca en la demo, ni sin el enlace.
 */
class ResenasGoogleTest extends TestCase
{
    use RefreshDatabase;

    private const ENLACE = 'https://g.page/r/CZe8J6hdtkp4ECE/review';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-27 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function paqueteDe(array $columnas = []): Package
    {
        return $this->paquete([
            'destinatario_nombre' => 'María Fernández',
            'destinatario_telefono' => '+59171234567',
        ], $columnas);
    }

    /** Lo que ve quien acertó los 4 dígitos de su celular. */
    private function seguimiento(Package $paquete): string
    {
        $this->post('/seguimiento', ['codigo' => $paquete->codigo, 'digitos' => '4567'])->assertRedirect('/seguimiento/' . $paquete->codigo);

        return (string) $this->get('/seguimiento/' . $paquete->codigo)->assertOk()->getContent();
    }

    public function test_el_enlace_es_el_de_la_ficha_de_encarbox(): void
    {
        $this->assertSame(self::ENLACE, config('encarbox.sitio.resenas_google'));
    }

    public function test_el_seguimiento_la_pide_solo_con_el_paquete_entregado(): void
    {
        $esperando = $this->paqueteDe();
        $this->assertStringNotContainsString('Dejar mi reseña en Google', $this->seguimiento($esperando));

        $entregado = $this->paqueteDe(['estado' => 'entregado', 'fecha_entrega' => now()]);
        $html = $this->seguimiento($entregado);

        // Desde el 3 de diciembre, primero «¿Cómo le fue?» (App\Services\Calificaciones): la reseña, después de calificar
        $this->assertStringContainsString('¿Cómo le fue con su paquete?', $html);
        $this->assertStringNotContainsString('Dejar mi reseña en Google', $html);
        $this->post('/seguimiento/' . $entregado->codigo . '/calificar', ['estrellas' => 5]);
        $html = (string) $this->get('/seguimiento/' . $entregado->codigo)->assertOk()->getContent();
        // Se abre aparte, en Google
        $this->assertMatchesRegularExpression('#<a[^>]*href="' . preg_quote(self::ENLACE, '#') . '"[^>]*target="_blank" rel="noopener"#', $html);
    }

    public function test_la_pagina_del_vendedor_la_pide_cuando_ya_tiene_algo_entregado(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->paqueteDe();

        $this->assertStringNotContainsString('Dejar mi reseña en Google', (string) $this->get($vendedor->url())->getContent());

        $this->paqueteDe(['estado' => 'entregado', 'fecha_entrega' => now()]);
        $html = (string) $this->get($vendedor->url())->assertOk()->getContent();

        $this->assertStringContainsString('¿Le gusta nuestro servicio?', $html);
        $this->assertStringContainsString('href="' . self::ENLACE . '"', $html);
    }

    public function test_sin_el_enlace_o_en_la_demo_no_se_pide(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $entregado = $this->paqueteDe(['estado' => 'entregado', 'fecha_entrega' => now()]);

        config(['encarbox.sitio.resenas_google' => '']);
        $this->assertStringNotContainsString('Dejar mi reseña', $this->seguimiento($entregado));
        $this->assertStringNotContainsString('Dejar mi reseña', (string) $this->get($vendedor->url())->getContent());

        config(['encarbox.sitio.resenas_google' => self::ENLACE, 'encarbox.demo' => true]);
        $this->assertStringNotContainsString('Dejar mi reseña', $this->seguimiento($entregado));
        $this->assertStringNotContainsString('Dejar mi reseña', (string) $this->get($vendedor->url())->getContent());
    }
}
