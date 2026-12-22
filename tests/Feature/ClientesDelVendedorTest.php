<?php

namespace Tests\Feature;

use App\Models\Vendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * «Elegir de mis clientes», al anotar un pedido (App\Services\ClientesDelVendedor, 22 de diciembre). Franz eligió el celular
 * completo en la lista; no va en la página, sino que se pide al tocar el botón.
 */
class ClientesDelVendedorTest extends TestCase
{
    use RefreshDatabase;

    private Vendedor $vendedor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-22 10:00:00');
        $this->vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function envio(string $nombre, string $celular, array $columnas = [], string $remitente = '70000099'): void
    {
        $this->paquete(['remitente_telefono' => $remitente, 'destinatario_nombre' => $nombre, 'destinatario_telefono' => $celular], $columnas);
    }

    public function test_uno_por_celular_con_el_ultimo_nombre_y_en_orden_alfabetico(): void
    {
        $this->envio('Ana Roja', '+59171111234', ['created_at' => '2025-10-01 10:00:00', 'estado' => 'entregado']);
        $this->envio('Luis Vargas', '+59172222345', ['created_at' => '2026-12-01 10:00:00']);
        $this->envio('Ana Rojas', '+59171111234', ['created_at' => '2026-12-20 10:00:00']);
        $this->envio('Cliente de Afuera', '+5491123456789', ['created_at' => '2026-12-21 10:00:00']);
        $this->envio('José', '+59173330002');
        $this->envio('José', '+59173330001');
        $this->envio('Álvaro Paz', '+59171110000');
        // De otra vendedora, y lo que le guardamos a ella: no
        $this->envio('De Otra Tienda', '+59173333456', remitente: '70000098');
        $this->envio('Tienda Sol', '+59170000099');

        $respuesta = $this->getJson("/v/{$this->vendedor->enlace}/pedidos/clientes")->assertOk()
            ->assertExactJson(['clientes' => [
                ['nombre' => 'Álvaro Paz', 'celular' => '71110000', 'detalle' => '1 paquete, el 22 de diciembre'],
                ['nombre' => 'Ana Rojas', 'celular' => '71111234', 'detalle' => '2 paquetes, el último el 20 de diciembre'],
                ['nombre' => 'Cliente de Afuera', 'celular' => '+54 9 11 2345-6789', 'detalle' => '1 paquete, el 21 de diciembre'],
                // Dos José distintos: los dos, cada uno con su celular
                ['nombre' => 'José', 'celular' => '73330001', 'detalle' => '1 paquete, el 22 de diciembre'],
                ['nombre' => 'José', 'celular' => '73330002', 'detalle' => '1 paquete, el 22 de diciembre'],
                ['nombre' => 'Luis Vargas', 'celular' => '72222345', 'detalle' => '1 paquete, el 1 de diciembre'],
            ]]);
        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));

        // Lo elegido se anota tal cual, también el de otro país
        foreach (['71111234', '+54 9 11 2345-6789'] as $celular) {
            $this->postJson("/v/{$this->vendedor->enlace}/pedidos", ['nombre' => 'Ana Rojas', 'celular' => $celular, 'que_es' => 'Ropa'])->assertCreated();
        }

        $this->getJson('/v/' . str_repeat('a', 20) . '/pedidos/clientes')->assertNotFound();
    }

    public function test_el_boton_esta_si_tiene_clientes_y_la_pagina_no_lleva_sus_celulares(): void
    {
        $this->get('/v/' . $this->vendedor->enlace)->assertOk()->assertDontSee('data-elegir-cliente', false);

        $this->envio('Ana Rojas', '+59171111234');
        $this->get('/v/' . $this->vendedor->enlace)->assertOk()
            ->assertSee('Elegir de mis clientes')
            ->assertSee("/v/{$this->vendedor->enlace}/pedidos/clientes", false)
            ->assertDontSee('71111234');
    }
}
