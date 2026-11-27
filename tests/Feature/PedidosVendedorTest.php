<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Filament\Resources\VendedorResource\Pages\ListVendedores;
use App\Models\Package;
use App\Models\PedidoVendedor;
use App\Models\Vendedor;
use App\Services\PedidosVendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Los pedidos que el vendedor anota en su enlace antes de traerlos (27 de noviembre, a pedido de Franz): uno por uno,
 * pegando una lista o subiendo un Excel, con solo el nombre, el celular y qué es. En la oficina se traen a Registrar
 * paquete y, al guardar, quedan unidos a su paquete.
 */
class PedidosVendedorTest extends TestCase
{
    use RefreshDatabase;

    private Vendedor $vendedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ruta(string $nombre, array $mas = []): string
    {
        return route($nombre, ['enlace' => $this->vendedor->enlace] + $mas);
    }

    private function anotar(string $nombre, string $celular, string $queEs, ?Vendedor $de = null): PedidoVendedor
    {
        [$pedido] = PedidosVendedor::agregar($de ?? $this->vendedor, ['nombre' => $nombre, 'celular' => $celular, 'que_es' => $queEs]);

        return $pedido;
    }

    /** Un Excel con estas filas, para subirlo. */
    private function excel(array $filas): UploadedFile
    {
        $libro = new Spreadsheet();
        $libro->getActiveSheet()->fromArray($filas);
        $ruta = tempnam(sys_get_temp_dir(), 'excel') . '.xlsx';
        (new Xlsx($libro))->save($ruta);

        return UploadedFile::fake()->createWithContent('pedidos.xlsx', (string) file_get_contents($ruta));
    }

    public function test_su_pagina_tiene_donde_anotarlos_y_muestra_los_que_faltan_traer(): void
    {
        $this->anotar('maría fernández', '7000 0001', 'caja de zapatos');

        $this->get($this->vendedor->url())
            ->assertOk()
            ->assertSee('Pedidos por traer')
            ->assertSee('Uno por uno')
            ->assertSee('Pegar una lista')
            ->assertSee('Subir Excel')
            ->assertSee('María Fernández')
            ->assertSee('70000001')
            ->assertSee('Caja de zapatos')
            ->assertSee($this->ruta('vendedor.pedidos.plantilla'), false);
    }

    public function test_uno_por_uno_guarda_con_las_mayusculas_del_registro_y_dice_lo_que_falta(): void
    {
        $this->postJson($this->ruta('vendedor.pedidos.agregar'), ['nombre' => 'JUAN PÉREZ', 'celular' => '+591 7000 0002', 'que_es' => 'polera; gorra'])
            ->assertCreated()
            ->assertJson(['pedido' => ['nombre' => 'Juan Pérez', 'celular' => '70000002', 'que_es' => 'Polera, gorra'], 'cuantos' => 1]);

        $this->assertSame('+59170000002', PedidoVendedor::sole()->destinatario_telefono);

        $this->postJson($this->ruta('vendedor.pedidos.agregar'), ['nombre' => '', 'celular' => '123', 'que_es' => ''])
            ->assertStatus(422)
            ->assertJson(['errores' => [
                'nombre' => 'Falta el nombre del destinatario.',
                'celular' => 'El celular no es válido: en Bolivia, 8 dígitos (71234567); de otro país, con su código (+54…).',
                'que_es' => 'Falta qué es.',
            ]]);

        // El mismo, dos veces, no
        $this->postJson($this->ruta('vendedor.pedidos.agregar'), ['nombre' => 'Juan Pérez', 'celular' => '70000002', 'que_es' => 'Polera, gorra'])
            ->assertStatus(422)
            ->assertJsonPath('errores.general', 'Ya lo tenía anotado: Juan Pérez, Polera, gorra.');

        $this->assertSame(1, PedidoVendedor::count());
    }

    public function test_sin_javascript_el_formulario_vuelve_a_su_pagina(): void
    {
        $this->post($this->ruta('vendedor.pedidos.agregar'), ['nombre' => 'Ana Rojas', 'celular' => '70000003', 'que_es' => 'Libro'])
            ->assertRedirect($this->vendedor->url() . '#pedidos')
            ->assertSessionHas('pedidos_aviso', 'Anotado: Ana Rojas.');

        $this->post($this->ruta('vendedor.pedidos.agregar'), ['nombre' => 'Ana Rojas'])
            ->assertSessionHasErrors(['celular', 'que_es'], null, 'pedidos');
    }

    public function test_una_lista_pegada_de_excel_o_de_whatsapp(): void
    {
        $texto = "Nombre\tCelular\tQué es\n"
            . "María Fernández\t70000001\tCaja de zapatos\n"
            . "2) juan lopez, 7000-0002, zapatos\n"
            . "Pedro Ramos 70000004\n"
            . "\n"
            . "Ana Rojas\nCel: 70000003\nProducto: perfume\n";

        $respuesta = $this->postJson($this->ruta('vendedor.pedidos.lista'), ['texto' => $texto])->assertOk();

        $this->assertSame(['María Fernández', 'Juan Lopez', 'Ana Rojas'], array_column($respuesta->json('guardados'), 'nombre'));
        $this->assertSame([['donde' => 'Renglón 4', 'texto' => 'Pedro Ramos 70000004', 'error' => 'Falta qué es.']], $respuesta->json('errores'));
        // En el cuadro queda solo lo que falta corregir
        $this->assertSame('Pedro Ramos 70000004', $respuesta->json('sobrante'));
        $this->assertSame(3, $respuesta->json('cuantos'));

        // La misma lista otra vez no los repite
        $otra = $this->postJson($this->ruta('vendedor.pedidos.lista'), ['texto' => $texto])->assertOk();
        $this->assertSame([], $otra->json('guardados'));
        $this->assertSame(3, PedidoVendedor::count());
    }

    public function test_en_whatsapp_de_a_tres_renglones(): void
    {
        $filas = PedidosVendedor::leerTexto("María Pérez\n70000001\ncamisa\nJuan López\n70000002\nzapatos");

        $this->assertSame([['María Pérez', '70000001', 'camisa'], ['Juan López', '70000002', 'zapatos']],
            array_map(fn ($f) => [$f['nombre'], $f['celular'], $f['que_es']], $filas));

        // Un renglón entero no se junta con el que sigue: el que no tiene celular vuelve con lo que le falta
        $filas = PedidosVendedor::leerTexto("María 70000001 camisa\nJuan zapatos");
        $this->assertSame('camisa', $filas[0]['que_es']);
        $this->assertSame('No encontramos el celular.', $filas[1]['error']);
    }

    public function test_subir_un_excel_con_la_plantilla(): void
    {
        $archivo = $this->excel([
            ['Nombre del destinatario', 'Celular', 'Qué es'],
            ['María Fernández', 70000001, 'Caja de zapatos'],
            ['Juan Pérez', '', 'Polera'],
            ['', '', ''],
            ['Ana Rojas', '7000 0003', 'Perfume'],
        ]);

        $respuesta = $this->post($this->ruta('vendedor.pedidos.excel'), ['archivo' => $archivo], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(['María Fernández', 'Ana Rojas'], array_column($respuesta->json('guardados'), 'nombre'));
        $this->assertSame('Fila 3', $respuesta->json('errores.0.donde'));
        $this->assertSame('Falta el celular.', $respuesta->json('errores.0.error'));

        // Lo que no es un Excel no se lee
        $this->post($this->ruta('vendedor.pedidos.excel'), ['archivo' => UploadedFile::fake()->create('foto.png', 10)], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('errores.general', 'Suba un archivo de Excel (.xlsx o .xls) o un .csv.');
    }

    public function test_la_plantilla_se_baja_y_se_lee(): void
    {
        $respuesta = $this->get($this->ruta('vendedor.pedidos.plantilla'))->assertOk();
        $this->assertStringContainsString('pedidos-encarbox.xlsx', (string) $respuesta->headers->get('Content-Disposition'));

        // Vacía, no trae pedidos (ni la fila de los títulos, ni el ejemplo de la otra hoja)
        $this->assertSame([], PedidosVendedor::leerExcel(PedidosVendedor::plantilla(), 'xlsx'));
    }

    public function test_corregir_y_quitar_solo_los_suyos(): void
    {
        $pedido = $this->anotar('María Fernández', '70000001', 'Caja');
        $otro = Vendedor::anotar('70000088', 'Tienda Luna');
        $ajeno = $this->anotar('Juan Pérez', '70000002', 'Libro', $otro);

        $this->postJson($this->ruta('vendedor.pedidos.editar', ['pedido' => $pedido->id]), ['nombre' => 'María Fernández Rojas', 'celular' => '70000001', 'que_es' => 'Caja grande'])
            ->assertOk()
            ->assertJsonPath('pedido.que_es', 'Caja grande');

        // El de otro vendedor, con este enlace, no existe
        $this->postJson($this->ruta('vendedor.pedidos.editar', ['pedido' => $ajeno->id]), ['nombre' => 'X', 'celular' => '70000002', 'que_es' => 'Y'])->assertNotFound();
        $this->deleteJson($this->ruta('vendedor.pedidos.quitar', ['pedido' => $ajeno->id]))->assertNotFound();
        $this->assertSame('Libro', $ajeno->fresh()->descripcion);

        $this->deleteJson($this->ruta('vendedor.pedidos.quitar', ['pedido' => $pedido->id]))->assertOk()->assertJson(['cuantos' => 0]);
        $this->assertNull($pedido->fresh());

        $this->anotar('Ana Rojas', '70000003', 'Perfume');
        $this->deleteJson($this->ruta('vendedor.pedidos.quitar-todos'))->assertOk()->assertJson(['quitados' => 1]);
        $this->assertNotNull($ajeno->fresh());
    }

    public function test_un_enlace_que_no_existe_no_anota_nada(): void
    {
        $this->postJson(route('vendedor.pedidos.agregar', ['enlace' => str_repeat('a', 20)]), ['nombre' => 'Ana', 'celular' => '70000003', 'que_es' => 'Libro'])
            ->assertNotFound();

        $this->assertSame(0, PedidoVendedor::count());
    }

    public function test_hasta_200_por_traer_y_a_los_30_dias_se_borran(): void
    {
        $filas = [];

        for ($i = 0; $i < PedidosVendedor::MAXIMO + 2; $i++) {
            $filas[] = ['donde' => 'Fila ' . ($i + 2), 'texto' => '', 'nombre' => 'Cliente ' . $i, 'celular' => '7000' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'que_es' => 'Caja'];
        }

        $resultado = PedidosVendedor::agregarVarios($this->vendedor, $filas);
        $this->assertCount(PedidosVendedor::MAXIMO, $resultado['guardados']);
        $this->assertCount(2, $resultado['errores']);
        $this->assertStringStartsWith('Llegó al máximo de 200', $resultado['errores'][0]['error']);

        Carbon::setTestNow(now()->addDays(31));
        $this->assertSame(0, PedidosVendedor::cuantos($this->vendedor));
        $this->assertSame(PedidosVendedor::MAXIMO, PedidosVendedor::olvidarViejos());
    }

    public function test_en_el_registro_se_traen_y_al_guardar_quedan_unidos_a_su_paquete(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $uno = $this->anotar('María Fernández', '70000001', 'Caja de zapatos');
        $dos = $this->anotar('Juan Pérez', '70000002', 'Polera');

        $pagina = Livewire::test(CreatePackage::class)
            ->assertActionVisible('traerPedidos')
            ->callAction('traerPedidos', ['vendedor' => $this->vendedor->id])
            ->assertNotified('Se trajeron 2 pedidos de Tienda Sol')
            ->assertSet('data.remitente_nombre', 'Tienda Sol')
            ->assertSet('data.remitente_telefono', '70000099');

        $paquetes = array_values($pagina->get('data.paquetes'));
        $this->assertCount(2, $paquetes);
        $this->assertSame(['María Fernández', '70000001', 'Caja de zapatos', $uno->id], [$paquetes[0]['destinatario_nombre'], $paquetes[0]['destinatario_telefono'], $paquetes[0]['descripcion'], $paquetes[0]['pedido_id']]);
        // Lo demás, con sus valores de siempre
        $this->assertEquals(config('encarbox.costo_por_defecto'), $paquetes[1]['costo_almacenaje']);
        $this->assertSame('buen_estado', $paquetes[1]['estado_recepcion']);

        // Traerlos otra vez no los repite
        $pagina->callAction('traerPedidos', ['vendedor' => $this->vendedor->id]);
        $this->assertCount(2, $pagina->get('data.paquetes'));

        $claves = array_keys($pagina->get('data.paquetes'));
        foreach ($claves as $clave) {
            $pagina->set("data.paquetes.{$clave}.ubicacion", 'B4');
        }

        $pagina->call('create')->assertHasNoFormErrors();

        $paquete = Package::query()->where('destinatario_nombre', 'Juan Pérez')->sole();
        $this->assertSame(['registrado', $paquete->id], [$dos->fresh()->estado, $dos->fresh()->package_id]);
        $this->assertSame(0, PedidosVendedor::cuantos($this->vendedor));
        // Ya no se ofrece
        Livewire::test(CreatePackage::class)->assertActionHidden('traerPedidos');
    }

    public function test_un_pedido_que_otra_persona_ya_registro_no_se_registra_dos_veces(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $pedido = $this->anotar('María Fernández', '70000001', 'Caja');

        $pagina = Livewire::test(CreatePackage::class)->callAction('traerPedidos', ['vendedor' => $this->vendedor->id]);
        $clave = array_key_first($pagina->get('data.paquetes'));
        $pagina->set("data.paquetes.{$clave}.ubicacion", 'B4');

        // Mientras tanto, otra persona lo registró
        $otro = $this->paquete(['remitente_telefono' => '70000099']);
        PedidosVendedor::registrar($pedido->id, $otro, 'x');

        $pagina->call('create')->assertHasErrors(["data.paquetes.{$clave}.destinatario_nombre"]);
        $this->assertSame(1, Package::count());
    }

    public function test_el_celular_del_remitente_ofrece_traer_sus_pedidos(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $this->anotar('María Fernández', '70000001', 'Caja');

        Livewire::test(CreatePackage::class)
            ->set('data.remitente_telefono', '7000 0099')
            ->assertSee('Traer su pedido anotado')
            ->call('mountFormComponentAction', 'data.remitente_telefono', 'traerDelRemitente', ['vendedor' => $this->vendedor->id])
            ->call('callMountedFormComponentAction')
            ->assertNotified('Se trajo 1 pedido de Tienda Sol')
            ->assertDontSee('Traer su pedido anotado');
    }

    public function test_subir_un_excel_al_registro(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $pagina = Livewire::test(CreatePackage::class)
            ->callAction('subirExcel', ['archivo' => $this->excel([
                ['Nombre', 'Celular', 'Producto'],
                ['María Fernández', '70000001', 'Caja'],
                ['Juan Pérez', 'sin número', 'Libro'],
            ])])
            ->assertNotified('Se pasó 1 paquete a la lista');

        $paquetes = array_values($pagina->get('data.paquetes'));
        $this->assertSame(['María Fernández'], array_column($paquetes, 'destinatario_nombre'));
        $this->assertNull($paquetes[0]['pedido_id'] ?? null);
    }

    public function test_en_vendedores_se_ve_cuantos_anoto(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $this->anotar('María Fernández', '70000001', 'Caja');
        $this->anotar('Juan Pérez', '70000002', 'Libro');

        Livewire::test(ListVendedores::class)->assertSee('2 pedidos anotados');
    }

    public function test_el_repartidor_no_registra_ni_trae_pedidos(): void
    {
        $this->actingAs($this->usuario('repartidor'));

        $this->get(\App\Filament\Resources\PackageResource::getUrl('create'))->assertForbidden();
    }
}
