<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Vendedor;
use App\Services\PaqueteDelVendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * El buscador de la app del vendedor, en todos sus paquetes (PaqueteDelVendedor::buscarEnTodo, 22 de diciembre, a pedido de
 * Franz): por nombre, número, celular o qué es, sin elegir el mes. El celular de su cliente no se muestra.
 */
class BuscadorVendedorTest extends TestCase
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

    private function suyo(string $nombre, string $celular, string $queEs, array $columnas = []): Package
    {
        return $this->paquete(['remitente_telefono' => '70000099', 'destinatario_nombre' => $nombre, 'destinatario_telefono' => $celular, 'descripcion' => $queEs], $columnas);
    }

    /** Los nombres que encuentra, en el orden en que salen. */
    private function encuentra(string $texto): ?array
    {
        $resultado = PaqueteDelVendedor::buscarEnTodo($this->vendedor, $texto);

        return $resultado === null ? null : $resultado['paquetes']->pluck('destinatario_nombre')->all();
    }

    public function test_por_nombre_numero_celular_o_que_es_de_cualquier_mes(): void
    {
        $vieja = $this->suyo('María Fernández', '+59171111234', 'Zapatillas talla 36', ['created_at' => now()->subMonths(5), 'estado' => 'entregado', 'fecha_entrega' => now()->subMonths(5)]);
        $this->suyo('José Ñuñez', '+59172222345', 'Perfume');
        $this->paquete(['remitente_telefono' => '70000098', 'destinatario_nombre' => 'María Ajena', 'destinatario_telefono' => '+59171111234', 'descripcion' => 'Zapatillas']);

        foreach (['maria', 'MARÍA fernandez', 'fernández maría', 'zapatillas', 'maria 36', '71111234', '+591 7111 1234', '711 11 234', '1234', $vieja->codigo, substr($vieja->codigo, 4), strtolower(str_replace('-', ' ', $vieja->codigo))] as $texto) {
            $this->assertSame(['María Fernández'], $this->encuentra($texto), $texto);
        }

        $this->assertSame(['José Ñuñez'], $this->encuentra('jose nunez'));
        $this->assertSame([], $this->encuentra('maria perfume'));
        // Con menos de 4 cifras no se busca en los celulares; con una letra, no se busca
        $this->assertSame([], $this->encuentra('222'));
        $this->assertNull($this->encuentra('m'));
        $this->assertNull($this->encuentra(' - '));
        // Los más nuevos primero
        $this->suyo('Zapata Juan', '+59173333456', 'Libro', ['created_at' => now()->subDay()]);
        $this->assertSame(['Zapata Juan', 'María Fernández'], $this->encuentra('zapat'));
    }

    public function test_la_respuesta_no_lleva_el_celular_ni_montos(): void
    {
        $p = $this->suyo('Ana Rojas', '+59171111234', 'Zapatillas', ['created_at' => '2025-11-03 10:00:00', 'estado' => 'entregado', 'fecha_entrega' => '2025-11-05 10:00:00']);
        $buscar = fn (string $q, ?string $enlace = null) => $this->get('/v/' . ($enlace ?? $this->vendedor->enlace) . '/buscar?q=' . rawurlencode($q));

        $buscar('71111234')->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee(['1 paquete encontrado', 'Ana Rojas', 'Zapatillas', $p->codigo, 'Recibido el 3 de noviembre de 2025', "/paquete/{$p->codigo}"])
            ->assertDontSee(['71111234', 'Bs ', '<html'], false);
        $buscar('<b>nadie</b>')->assertOk()->assertSee('Ningún paquete coincide con «<b>nadie</b>»')->assertDontSee('<b>', false);
        $buscar('a')->assertNoContent();
        $this->get("/v/{$this->vendedor->enlace}/buscar?q[]=ana")->assertNoContent();
        $buscar('ana', str_repeat('a', 20))->assertNotFound()->assertDontSee('Ana Rojas');
    }

    public function test_con_muchos_muestra_los_mas_nuevos_y_lo_dice(): void
    {
        for ($i = 1; $i <= PaqueteDelVendedor::MAXIMO_BUSQUEDA + 2; $i++) {
            $this->suyo("Cliente {$i}", '+59171111234', 'Ropa', ['created_at' => now()->subDays($i)]);
        }

        $html = (string) $this->get("/v/{$this->vendedor->enlace}/buscar?q=ropa")->assertOk()
            ->assertSee(['52 paquetes encontrados', 'Se muestran los 50 más nuevos'])->getContent();
        $this->assertSame(50, substr_count($html, 'data-abrir-paquete'));
        $this->assertStringNotContainsString('Cliente 52<', $html);
    }

    public function test_el_buscador_esta_aunque_no_tenga_nada_reciente(): void
    {
        $this->get('/v/' . $this->vendedor->enlace)->assertOk()->assertDontSee('data-buscar', false);

        $this->suyo('Ana Rojas', '+59171111234', 'Ropa', ['created_at' => now()->subMonths(4), 'estado' => 'entregado', 'fecha_entrega' => now()->subMonths(4)]);
        $this->get('/v/' . $this->vendedor->enlace)->assertOk()
            ->assertSee("/v/{$this->vendedor->enlace}/buscar\"", false)
            ->assertSee('No nos dejó paquetes en los últimos 30 días')
            ->assertDontSee('data-chips', false);
    }
}
