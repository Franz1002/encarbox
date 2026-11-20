<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Filament\Resources\PackageResource\Pages\EditPackage;
use App\Models\Package;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El formulario de registro (20 de noviembre, a pedido de Franz): sin el interruptor de domicilio, que estaba en vano
 * (el domicilio lo pide el destinatario por WhatsApp), y con las mayúsculas del nombre y de la descripción corregidas
 * solas (App\Support\Mayusculas).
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

    public function test_editar_tampoco_tiene_el_interruptor_de_domicilio_y_no_lo_toca(): void
    {
        // Desde el 20 de noviembre, a pedido de Franz, tampoco en Editar: el domicilio se atiende desde WhatsApp y el
        // Mapa de domicilios. Guardar otra cosa deja el domicilio en marcha como estaba
        $this->actingAs($this->usuario('admin'));
        $paquete = $this->paquete(['ubicacion' => 'B4'], [
            'domicilio' => true, 'domicilio_estado' => 'programado', 'domicilio_direccion' => 'Calle Sucre 123', 'domicilio_monto' => 15,
        ]);

        Livewire::test(EditPackage::class, ['record' => $paquete->getRouteKey()])
            ->assertDontSee('Entrega a domicilio')
            ->assertDontSee('Monto del domicilio')
            ->fillForm(['costo_almacenaje' => 5])
            ->call('save')
            ->assertHasNoFormErrors();

        $paquete->refresh();
        $this->assertSame(5.0, (float) $paquete->costo_almacenaje);
        $this->assertTrue((bool) $paquete->domicilio);
        $this->assertSame(['programado', 'Calle Sucre 123', 15.0], [$paquete->domicilio_estado, $paquete->domicilio_direccion, (float) $paquete->domicilio_monto]);
    }

    public function test_el_nombre_y_la_descripcion_se_corrigen_solos(): void
    {
        $this->actingAs($this->usuario('cajero'));

        [$pagina, $claves] = $this->formulario([
            $this->paqueteDelFormulario('maría DE LOS ángeles', '70000001', ['descripcion' => 'camisa;libro']),
            $this->paqueteDelFormulario('JUAN PÉREZ', '70000002', ['descripcion' => 'CELULAR SAMSUNG']),
        ]);

        // Al salir del campo ya se ven corregidos, también en el título del paquete
        $pagina->assertSet("data.paquetes.{$claves[0]}.destinatario_nombre", 'María de los Ángeles')
            ->assertSet("data.paquetes.{$claves[0]}.descripcion", 'Camisa; Libro')
            ->assertSet("data.paquetes.{$claves[1]}.destinatario_nombre", 'Juan Pérez')
            ->assertSet("data.paquetes.{$claves[1]}.descripcion", 'Celular samsung')
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(
            [['María de los Ángeles', 'Camisa; Libro'], ['Juan Pérez', 'Celular samsung']],
            Package::query()->orderBy('id')->get()->map(fn (Package $p): array => [$p->destinatario_nombre, $p->descripcion])->all(),
        );
    }

    public function test_en_editar_solo_se_corrige_lo_que_se_toca(): void
    {
        $this->actingAs($this->usuario('admin'));
        $paquete = $this->paquete(['destinatario_nombre' => 'cliente de siempre', 'descripcion' => 'caja chica', 'ubicacion' => 'B4']);

        // Guardar otro dato no cambia el nombre ni la descripción de antes
        Livewire::test(EditPackage::class, ['record' => $paquete->getRouteKey()])
            ->fillForm(['costo_almacenaje' => 5])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['cliente de siempre', 'caja chica'], [$paquete->fresh()->destinatario_nombre, $paquete->fresh()->descripcion]);

        // Lo que se toca, sí
        Livewire::test(EditPackage::class, ['record' => $paquete->getRouteKey()])
            ->fillForm(['destinatario_nombre' => 'ana quispe'])
            ->assertSet('data.destinatario_nombre', 'Ana Quispe')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Ana Quispe', $paquete->fresh()->destinatario_nombre);
    }
}
