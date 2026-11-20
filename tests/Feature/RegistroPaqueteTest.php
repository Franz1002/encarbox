<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Models\Package;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El formulario de registro (20 de noviembre, a pedido de Franz): sin el interruptor de domicilio, que estaba en vano
 * (el domicilio lo pide el destinatario por WhatsApp).
 */
class RegistroPaqueteTest extends TestCase
{
    use RefreshDatabase;

    private function paqueteDelFormulario(string $nombre, string $celular, array $mas = []): array
    {
        return $mas + [
            'destinatario_nombre' => $nombre,
            'destinatario_telefono' => $celular,
            'descripcion' => 'Caja',
            'bultos' => 1,
            'costo_almacenaje' => 3,
            'estado_recepcion' => 'buen_estado',
            // Sin el mueble armado, el casillero se escribe a mano
            'ubicacion' => 'B4',
        ];
    }

    /**
     * El formulario con estos paquetes: el primero va en el que trae vacío, los demás con "Agregar otro paquete".
     *
     * @return array{0: Testable, 1: array<int, string>}
     */
    private function formulario(array $paquetes, array $remitente = []): array
    {
        $pagina = Livewire::test(CreatePackage::class);
        $claves = [array_key_first($pagina->get('data.paquetes'))];

        for ($i = 1; $i < count($paquetes); $i++) {
            $pagina->call('mountFormComponentAction', 'data.paquetes', 'add')->call('callMountedFormComponentAction');
            $claves = array_keys($pagina->get('data.paquetes'));
        }

        $datos = $remitente + ['remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '70000099', 'paquetes' => []];

        foreach (array_values($paquetes) as $i => $paquete) {
            $datos['paquetes'][$claves[$i]] = $paquete + ['ubicacion' => $pagina->get("data.paquetes.{$claves[$i]}.ubicacion")];
        }

        return [$pagina->fillForm($datos), $claves];
    }

    public function test_el_registro_no_pregunta_por_el_domicilio(): void
    {
        $this->actingAs($this->usuario('cajero'));

        [$pagina] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001')]);

        $pagina->assertDontSee('Entrega a domicilio')
            ->assertDontSee('Monto del domicilio')
            ->call('create')
            ->assertHasNoFormErrors();

        // Queda para retirar en la oficina: el domicilio lo pide el destinatario por WhatsApp
        $paquete = Package::sole();
        $this->assertFalse((bool) $paquete->domicilio);
        $this->assertNull($paquete->domicilio_direccion);
        $this->assertNull($paquete->domicilio_monto);
    }
}
