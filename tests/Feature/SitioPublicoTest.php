<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** El sitio web público: abre sin sesión y nunca muestra datos de clientes. */
class SitioPublicoTest extends TestCase
{
    use RefreshDatabase;

    public static function paginas(): array
    {
        return [
            'inicio' => ['/'],
            'servicios' => ['/servicios'],
            'vendedores' => ['/vendedores'],
            'cómo funciona' => ['/como-funciona'],
            'tarifas' => ['/tarifas'],
            'cómo llegar' => ['/como-llegar'],
            'privacidad' => ['/privacidad'],
            'términos' => ['/terminos'],
            // Sin los 4 dígitos, el seguimiento no muestra nada del paquete (mira SeguimientoPaqueteTest)
            'seguimiento' => ['/seguimiento'],
        ];
    }

    #[DataProvider('paginas')]
    public function test_cada_pagina_abre_y_no_muestra_clientes(string $ruta): void
    {
        $this->paquete([
            'destinatario_nombre' => 'Destinataria Secreta Prueba',
            'destinatario_telefono' => '+59171234567',
            'remitente_nombre' => 'Remitente Secreto Prueba',
        ]);

        $this->get($ruta)
            ->assertOk()
            ->assertDontSee('Destinataria Secreta Prueba')
            ->assertDontSee('Remitente Secreto Prueba')
            ->assertDontSee('71234567');
    }

    public function test_el_aviso_de_que_el_sistema_esta_vivo(): void
    {
        // Para un monitor externo que avise si el sitio se cae
        $this->get('/up')->assertOk();
    }

    public function test_el_webhook_del_servicio_viejo_no_existe(): void
    {
        // Solo con WHATSAPP_ENABLED (el servicio en Node de la V1, apagado)
        $this->post('/webhook/whatsapp-conversacion', ['telefono' => '70000001'])->assertNotFound();
    }
}
