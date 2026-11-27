<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Filament\Resources\PackageResource\Pages\EditPackage;
use App\Models\Package;
use App\Models\Vendedor;
use App\Services\PedidosVendedor;
use App\Support\Telefono;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El país de cada celular (27 de noviembre, a pedido de Franz): al lado de cada campo, un botón con la bandera y el
 * código (Bolivia si va sin código) que abre la lista de países y pone el código en el campo. Y los números de Bolivia
 * que empiezan con 57, que la ATT le dio a ENTEL en 2026.
 */
class CelularPaisTest extends TestCase
{
    use RefreshDatabase;

    public function test_los_57_de_bolivia_valen_y_los_que_no_existen_no(): void
    {
        $this->assertSame('+59157123456', Telefono::normalizar('57123456'));
        $this->assertSame('+59171234567', Telefono::normalizar('7123 4567'));
        $this->assertSame('+59161234567', Telefono::normalizar('61234567'));
        // Los 58 todavía no los dio la ATT
        $this->assertNull(Telefono::normalizar('58123456'));
        $this->assertNull(Telefono::normalizar('51234567'));
    }

    public function test_la_lista_trae_bolivia_y_sus_vecinos_primero_y_despues_todos_por_nombre(): void
    {
        $paises = Telefono::paises();

        $this->assertSame(['BO', 'AR', 'BR', 'CL', 'PE', 'PY'], array_column(array_slice($paises, 0, 6), 0));
        $this->assertSame(['BO', 'Bolivia', 591, 1], $paises[0]);
        $this->assertGreaterThan(200, count($paises));
        $this->assertContains(['ES', 'España', 34, 1], $paises);

        // Después de los vecinos, por nombre
        $nombres = array_column(array_slice($paises, 6), 1);
        $this->assertSame('Afganistán', $nombres[0]);

        // Con +1, Estados Unidos es el principal; Canadá no
        $porIso = array_column($paises, null, 0);
        $this->assertSame(1, $porIso['US'][3]);
        $this->assertSame(0, $porIso['CA'][3]);

        $this->get(route('celular.paises'))->assertOk()->assertJsonPath('0', ['BO', 'Bolivia', 591, 1]);
    }

    public function test_el_pais_de_un_numero_y_su_boton(): void
    {
        $this->assertSame('BO', Telefono::pais(''));
        $this->assertSame('BO', Telefono::pais('71234567'));
        $this->assertSame('BO', Telefono::pais('+591 71234567'));
        $this->assertSame('AR', Telefono::pais('+54 9'));
        $this->assertSame('CA', Telefono::pais('+1 416 555 0100'));
        $this->assertSame('🇧🇴', Telefono::bandera('BO'));

        $boton = (string) Telefono::botonPais('+54 9 11 2345 6789');
        $this->assertStringContainsString('data-celular-pais', $boton);
        $this->assertStringContainsString('data-iso="AR"', $boton);
        $this->assertStringContainsString('+54', $boton);
        $this->assertStringContainsString('País del celular: Argentina (+54)', $boton);
    }

    public function test_un_numero_de_otro_pais_se_muestra_como_se_lee(): void
    {
        $this->assertSame('71234567', Telefono::corto('+59171234567'));
        $this->assertSame('+54 9 11 2345-6789', Telefono::corto('+5491123456789'));
        // Y se vuelve a guardar igual
        $this->assertSame('+5491123456789', Telefono::normalizar(Telefono::corto('+5491123456789')));
    }

    public function test_el_registro_lleva_el_pais_y_guarda_un_numero_de_otro_pais(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $pagina = Livewire::test(CreatePackage::class)->assertSee('data-celular-pais', false);
        $clave = array_key_first($pagina->get('data.paquetes'));

        $pagina->fillForm([
            'remitente_nombre' => 'Tienda Sol',
            'remitente_telefono' => '57123456',
            'paquetes' => [$clave => [
                'destinatario_nombre' => 'Lucía Gómez',
                'destinatario_telefono' => '+54 9 11 2345 6789',
                'descripcion' => 'Caja',
                'bultos' => 1,
                'costo_almacenaje' => 3,
                'estado_recepcion' => 'buen_estado',
                'ubicacion' => 'B4',
            ]],
        ])->call('create')->assertHasNoFormErrors();

        $paquete = Package::sole();
        $this->assertSame('+5491123456789', $paquete->destinatario_telefono);
        $this->assertSame('+59157123456', $paquete->remitente_telefono);
    }

    public function test_editar_muestra_el_numero_como_lo_dice_el_personal_y_guardar_no_lo_cambia(): void
    {
        $this->actingAs($this->usuario('admin'));
        $paquete = $this->paquete(['destinatario_telefono' => '70000001', 'remitente_telefono' => '+5491123456789', 'ubicacion' => 'B4']);

        Livewire::test(EditPackage::class, ['record' => $paquete->getRouteKey()])
            ->assertSet('data.destinatario_telefono', '70000001')
            ->assertSet('data.remitente_telefono', '+54 9 11 2345-6789')
            ->assertSee('data-iso="AR"', false)
            ->call('save')
            ->assertHasNoFormErrors();

        $paquete->refresh();
        $this->assertSame(['+59170000001', '+5491123456789'], [$paquete->destinatario_telefono, $paquete->remitente_telefono]);
    }

    public function test_entregar_paquete_lleva_el_pais_al_confirmar_el_celular(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete(['destinatario_telefono' => '+5491123456789']);

        Livewire::test(EntregaPaquete::class)
            ->call('buscar', $paquete->codigo)
            ->assertSee('data-celular-pais', false);
    }

    public function test_los_pedidos_del_vendedor_aceptan_los_57_y_los_de_otro_pais(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        $filas = PedidosVendedor::leerTexto("María Pérez 57123456 camisa\nJuan López, +54 9 11 2345 6789, zapatos\nAna Rojas 58123456 libro");
        $resultado = PedidosVendedor::agregarVarios($vendedor, $filas);

        $this->assertSame(['+59157123456', '+5491123456789'], $resultado['guardados']->pluck('destinatario_telefono')->all());
        $this->assertSame('Renglón 3', $resultado['errores'][0]['donde']);
        $this->assertStringStartsWith('El celular no es válido', $resultado['errores'][0]['error']);

        $this->get($vendedor->url())->assertOk()->assertSee('data-celular-pais', false)->assertSee('+54 9 11 2345-6789');
    }

    public function test_el_sitio_lleva_el_pais_en_quiero_ser_vendedor(): void
    {
        $this->get('/vendedores')->assertOk()->assertSee('data-celular-pais', false)->assertSee('celular-pais.js', false);
    }
}
