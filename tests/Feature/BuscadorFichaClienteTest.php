<?php

namespace Tests\Feature;

use App\Filament\Busqueda\BusquedaGeneral;
use App\Filament\Pages\FichaCliente;
use App\Filament\Pages\MiRuta;
use App\Models\Movimiento;
use App\Models\Vendedor;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El buscador de arriba (App\Filament\Busqueda\BusquedaGeneral) y la ficha del cliente (App\Filament\Pages\FichaCliente).
 */
class BuscadorFichaClienteTest extends TestCase
{
    use RefreshDatabase;

    /** Los títulos de los resultados, por grupo. */
    private function buscar(string $texto): array
    {
        $resultados = (new BusquedaGeneral)->getResults($texto);

        return collect($resultados?->getCategories() ?? [])
            ->map(fn ($grupo) => collect($grupo)->map(fn ($r) => (string) $r->title)->values()->all())
            ->all();
    }

    public function test_encuentra_paquetes_clientes_y_vendedores(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete(['codigo' => 'ENB-K3A7UV', 'destinatario_nombre' => 'María Fernández', 'destinatario_telefono' => '+59170012345']);
        $this->paquete(['codigo' => 'ENB-OTRO01', 'destinatario_nombre' => 'Juan Pérez', 'destinatario_telefono' => '+59170099999']);
        Vendedor::anotar('62208746', 'Tienda María');

        // Por el número, como se escriba
        $this->assertSame(['ENB-K3A7UV · María Fernández'], $this->buscar('k3a7uv')['Paquetes']);
        // Por el talón
        $this->assertSame(['ENB-K3A7UV · María Fernández'], $this->buscar('#' . $paquete->id)['Paquetes']);
        // Por el nombre: el paquete, el cliente y el vendedor
        $todo = $this->buscar('maría');
        $this->assertSame(['ENB-K3A7UV · María Fernández'], $todo['Paquetes']);
        $this->assertSame(['María Fernández'], $todo['Clientes']);
        $this->assertSame(['Tienda María'], $todo['Vendedores']);
        // Por el celular, con espacios
        $this->assertSame(['María Fernández'], $this->buscar('7001 2345')['Clientes']);
        // Nada que ver
        $this->assertSame([], $this->buscar('zzzz'));
    }

    public function test_el_repartidor_no_tiene_buscador(): void
    {
        $this->paquete(['destinatario_nombre' => 'María Fernández']);
        $repartidor = $this->usuario('repartidor');
        $this->actingAs($repartidor);

        $this->assertSame([], $this->buscar('maría'));

        $this->get(MiRuta::getUrl())->assertOk();
        $this->assertFalse(Filament::isGlobalSearchEnabled());
    }

    public function test_caja_y_administradores_tienen_el_buscador_arriba(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $this->get('/admin/packages')->assertOk()->assertSee('fi-global-search', false);
    }

    public function test_la_ficha_junta_todo_lo_del_cliente(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $a = $this->paquete(['codigo' => 'ENB-AAAAA1', 'destinatario_nombre' => 'María Fernández', 'destinatario_telefono' => '+59170012345', 'remitente_nombre' => 'Tienda Sol'], [
            'estado' => 'entregado', 'domicilio' => true, 'domicilio_lat' => -17.39, 'domicilio_lng' => -66.16,
            'domicilio_direccion' => 'Referencia del cliente: Casa verde frente al parque',
        ]);
        $this->paquete(['codigo' => 'ENB-AAAAA2', 'destinatario_nombre' => 'María Fernández', 'destinatario_telefono' => '+59170012345']);
        $this->paquete(['codigo' => 'ENB-OTRO02', 'destinatario_nombre' => 'Otra Persona', 'destinatario_telefono' => '+59170099999']);
        Movimiento::create(['fecha' => now(), 'tipo' => 'domicilio', 'package_id' => $a->id, 'codigo' => $a->codigo, 'monto' => 18, 'metodo' => 'qr', 'descripcion' => 'Domicilio', 'user_id' => auth()->id()]);

        $this->get(FichaCliente::getUrl(['tel' => '59170012345']))
            ->assertOk()
            ->assertSee('María Fernández')
            ->assertSee('70012345')
            ->assertSee('ENB-AAAAA1')
            ->assertSee('ENB-AAAAA2')
            ->assertDontSee('ENB-OTRO02')
            ->assertDontSee('Otra Persona')
            ->assertSee('Casa verde frente al parque')
            ->assertSee('Bs 18')
            ->assertSee('Entregado a domicilio');
    }

    public function test_la_ficha_es_para_administradores_y_caja(): void
    {
        $this->paquete(['destinatario_telefono' => '+59170012345']);

        $this->actingAs($this->usuario('admin'))->get(FichaCliente::getUrl(['tel' => '59170012345']))->assertOk();
        $this->actingAs($this->usuario('repartidor'))->get(FichaCliente::getUrl(['tel' => '59170012345']))->assertForbidden();
    }
}
