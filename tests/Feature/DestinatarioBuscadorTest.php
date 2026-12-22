<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource;
use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Models\Package;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Registrar más rápido (22 de diciembre, a pedido de Franz): al escribir el nombre del destinatario, los clientes que ya
 * recibieron algo (DestinatariosController), y «Varios» y las demás descripciones de un toque.
 */
class DestinatarioBuscadorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-22 10:00:00');
        $this->actingAs($this->usuario('cajero'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function envio(string $nombre, string $celular, string $remitente, int $hace = 0): Package
    {
        return $this->paquete(['destinatario_nombre' => $nombre, 'destinatario_telefono' => $celular, 'remitente_telefono' => $remitente], ['created_at' => now()->subDays($hace)]);
    }

    private function busca(string $q, string $de = '70000099'): array
    {
        return $this->getJson(route('filament.admin.registro.destinatarios', ['q' => $q, 'de' => $de]))->assertOk()->json('vendedores');
    }

    public function test_primero_los_de_ese_remitente_y_cada_uno_con_su_celular(): void
    {
        $this->envio('Jose Ajeno', '+59173330009', '70000098');
        $this->envio('Jose', '+59173330001', '70000099', 5);
        $this->envio('Jose', '+59173330002', '70000099', 2);
        $this->envio('Jose', '+59173330002', '70000099', 1);
        $this->envio('Maria Jose', '+59173330003', '70000099');
        $this->envio('Otra Persona', '+59173330004', '70000099');

        $this->assertSame([
            ['nombre' => 'Jose', 'celular' => '73330002', 'detalle' => 'el último, el 21 de diciembre'],
            ['nombre' => 'Jose', 'celular' => '73330001', 'detalle' => 'el último, el 17 de diciembre'],
            ['nombre' => 'Maria Jose', 'celular' => '73330003', 'detalle' => 'el último, el 22 de diciembre'],
            ['nombre' => 'Jose Ajeno', 'celular' => '73330009', 'detalle' => 'De otro remitente · el último, el 22 de diciembre'],
        ], $this->busca('jose'));

        // Con el celular del remitente escrito de otra forma, o todavía sin escribir
        $this->assertSame('73330002', $this->busca('jose', '+591 7000 0099')[0]['celular']);
        $this->assertSame('De otro remitente · el último, el 22 de diciembre', $this->busca('jose ajeno', '')[0]['detalle']);
        // Por el celular, y lo que no busca nada
        $this->assertSame(['Otra Persona'], array_column($this->busca('0004'), 'nombre'));
        $this->assertSame([[], []], [$this->busca('j'), $this->busca('%%')]);
        $this->getJson(route('filament.admin.registro.destinatarios') . '?q[]=jose')->assertOk()->assertExactJson(['vendedores' => []]);
    }

    public function test_una_devolucion_a_la_vendedora_no_es_un_cliente(): void
    {
        $this->envio('Tienda Sol', '+59170000099', '73330001')->forceFill(['devolucion_vendedora' => true])->save();
        $this->assertSame([], $this->busca('tienda'));
    }

    public function test_solo_quienes_registran(): void
    {
        $url = route('filament.admin.registro.destinatarios', ['q' => 'jose']);
        $this->actingAs($this->usuario('repartidor'))->getJson($url)->assertForbidden();
        auth()->logout();
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_el_registro_lleva_las_sugerencias_y_las_descripciones_de_un_toque(): void
    {
        Livewire::test(CreatePackage::class)
            ->assertSeeHtml('registro/destinatarios')
            ->assertSeeHtml('data-eb-de="remitente_telefono"')
            ->assertSeeHtml('data-descripcion="Varios"')
            // En una devolución, la destinataria es la vendedora: siguen las de vendedores
            ->set('data.es_devolucion', true)
            ->assertDontSeeHtml('registro/destinatarios');

        $this->assertStringContainsString('data-descripcion="Artículos del hogar"', PackageResource::descripcionesRapidas()->toHtml());
        config(['encarbox.descripciones_rapidas' => []]);
        $this->assertStringNotContainsString('data-descripcion', PackageResource::descripcionesRapidas()->toHtml());
    }
}
