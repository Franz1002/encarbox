<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource;
use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Models\Package;
use App\Services\Casilleros;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Las tarifas de un toque en Registrar (5 de diciembre, a pedido de Franz: Bs 2 para los más chicos, además de 3, 5 y 7).
 * Solo en el sistema: el sitio web sigue con sus precios.
 */
class TarifasRapidasTest extends TestCase
{
    use RefreshDatabase;

    public function test_registrar_muestra_los_cuatro_precios(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $html = PackageResource::tarifasRapidas()->toHtml();
        foreach (['Bs 2', 'Bs 3', 'Bs 5', 'Bs 7'] as $precio) {
            $this->assertStringContainsString('>' . $precio . '</button>', $html);
        }
        $this->assertStringContainsString('data-tarifa="2"', $html);

        Livewire::test(CreatePackage::class)->assertSeeHtml('class="eb-tarifa-rapida"');
    }

    public function test_un_paquete_de_bs_2_se_registra_y_ocupa_un_lugar(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $pagina = Livewire::test(CreatePackage::class);
        $clave = array_key_first($pagina->get('data.paquetes'));

        $pagina->fillForm([
            'remitente_nombre' => 'Tienda Sol',
            'remitente_telefono' => '70000099',
            'paquetes' => [$clave => [
                'destinatario_nombre' => 'María Fernández',
                'destinatario_telefono' => '70000001',
                'descripcion' => 'Arete',
                'bultos' => 1,
                'costo_almacenaje' => 2,
                'estado_recepcion' => 'buen_estado',
                'ubicacion' => 'B4',
            ]],
        ])->call('create')->assertHasNoFormErrors();

        $this->assertEquals(2, (float) Package::sole()->costo_almacenaje);
        $this->assertSame(1, Casilleros::lugares(2, 1));
    }

    public function test_el_sitio_no_cambia(): void
    {
        $this->assertNotContains(2, array_map(fn ($t) => (int) $t["bs"], (array) config('encarbox.sitio.tarifas')));
    }
}
