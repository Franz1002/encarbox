<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Models\Vendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Las sugerencias del remitente en Registrar (5 de diciembre, a pedido de Franz): «sti» trae «Stiven Store» con su celular.
 */
class RemitenteBuscadorTest extends TestCase
{
    use RefreshDatabase;

    private function url(string $q): string
    {
        return route('filament.admin.registro.remitentes', ['q' => $q]);
    }

    public function test_busca_por_nombre_y_por_celular(): void
    {
        Vendedor::create(['nombre' => 'Stiven Store', 'telefono' => '+59170001234']);
        Vendedor::create(['nombre' => 'Tienda Sol', 'telefono' => '+59170005678']);
        Vendedor::create(['nombre' => 'Moda Stilo', 'telefono' => '+59170009999']);

        $this->actingAs($this->usuario('cajero'));

        $nombres = fn (string $q) => collect($this->getJson($this->url($q))->assertOk()->json('vendedores'))->pluck('nombre')->all();

        // Primero los que empiezan con lo escrito
        $this->assertSame(['Stiven Store', 'Moda Stilo'], $nombres('sti'));
        $this->assertSame(['Tienda Sol'], $nombres('5678'));
        $this->assertSame([], $nombres('s'));
        // Un % no es «cualquier cosa»
        $this->assertSame([], $nombres('%%'));

        $this->getJson($this->url('stiven'))->assertJsonPath('vendedores.0.celular', '70001234');
    }

    public function test_solo_quienes_registran(): void
    {
        $this->actingAs($this->usuario('repartidor'))->getJson($this->url('sti'))->assertForbidden();
        auth()->logout();
        $this->getJson($this->url('sti'))->assertUnauthorized();
    }

    public function test_el_nombre_lleva_el_buscador(): void
    {
        $this->actingAs($this->usuario('cajero'));
        Livewire::test(CreatePackage::class)->assertSeeHtml('data-eb-remitente=');
    }
}
