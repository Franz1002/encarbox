<?php

namespace Tests\Feature;

use App\Models\Acceso;
use App\Models\PedidoVendedor;
use App\Models\Vendedor;
use App\Services\LogoVendedor;
use App\Services\PedidosVendedor;
use Illuminate\Support\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** La consulta privada de la tienda en línea (mira "Tienda en línea"). */
class TiendaApiTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'clave-de-prueba-de-la-tienda';

    protected function setUp(): void
    {
        parent::setUp();
        config(['encarbox.tienda_token' => self::CLAVE]);
    }

    private function consultar(string $ruta, array $datos = [], ?string $clave = self::CLAVE)
    {
        return $this->postJson("/api/tienda/{$ruta}", $datos, $clave === null ? [] : ['Authorization' => 'Bearer ' . $clave]);
    }

    public function test_sin_clave_en_el_sistema_la_consulta_no_existe(): void
    {
        config(['encarbox.tienda_token' => null]);

        $this->consultar('vendedores/buscar', ['q' => 'Sol'])->assertNotFound();
    }

    public function test_sin_clave_o_con_otra_no_responde_y_la_otra_queda_en_el_registro(): void
    {
        Vendedor::anotar('70000099', 'Tienda Sol');

        $this->consultar('vendedores/buscar', ['q' => 'Sol'], null)->assertForbidden();
        $this->assertSame(0, Acceso::count());

        $this->consultar('vendedores/buscar', ['q' => 'Sol'], 'otra-clave')->assertForbidden();
        $acceso = Acceso::sole();
        $this->assertSame('tienda_clave', $acceso->tipo);
        $this->assertTrue($acceso->sospechoso);

        // También en el encabezado de respaldo
        $this->postJson('/api/tienda/vendedores/buscar', ['q' => 'Sol'], ['X-Encarbox-Clave' => self::CLAVE])->assertOk();
    }

    public function test_busca_por_nombre_o_celular_sin_el_enlace(): void
    {
        $sol = Vendedor::anotar('70000099', 'Tienda Sol');
        Vendedor::anotar('71234567', 'Modas Luna');

        $respuesta = $this->consultar('vendedores/buscar', ['q' => 'sol'])->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'vendedores')
            ->assertJsonPath('vendedores.0.id', $sol->id)
            ->assertJsonPath('vendedores.0.nombre', 'Tienda Sol')
            ->assertJsonPath('vendedores.0.telefono', $sol->telefono)
            ->assertJsonPath('vendedores.0.logo', null);

        $this->assertStringNotContainsString($sol->fresh()->enlace, $respuesta->getContent());

        $this->consultar('vendedores/buscar', ['q' => '7123 4567'])->assertJsonPath('vendedores.0.nombre', 'Modas Luna');
        // Muy corto: nada (saldría media lista)
        $this->consultar('vendedores/buscar', ['q' => 'a'])->assertJsonCount(0, 'vendedores');
    }

    public function test_trae_los_que_pide_por_numero(): void
    {
        $sol = Vendedor::anotar('70000099', 'Tienda Sol');
        $luna = Vendedor::anotar('71234567', 'Modas Luna');
        Vendedor::anotar('72222222', 'Otro');

        $this->consultar('vendedores', ['ids' => [$luna->id, (string) $sol->id, 99999, 'x']])->assertOk()
            ->assertJsonCount(2, 'vendedores')
            ->assertJsonPath('vendedores.0.id', $sol->id)
            ->assertJsonPath('vendedores.1.id', $luna->id);
    }

    public function test_da_el_logo_solo_si_tiene(): void
    {
        Storage::fake('local');
        $sol = Vendedor::anotar('70000099', 'Tienda Sol');

        $this->consultar("vendedores/{$sol->id}/logo")->assertNotFound();
        $this->consultar("vendedores/{$sol->id}/logo", [], 'otra-clave')->assertForbidden();

        $imagen = imagecreatetruecolor(300, 200);
        imagefill($imagen, 0, 0, imagecolorallocate($imagen, 255, 255, 255));
        imagefilledrectangle($imagen, 40, 40, 200, 150, imagecolorallocate($imagen, 200, 30, 30));
        ob_start();
        imagepng($imagen);
        LogoVendedor::guardar($sol, UploadedFile::fake()->createWithContent('logo.png', (string) ob_get_clean()));

        $this->consultar('vendedores', ['ids' => [$sol->id]])->assertJsonPath('vendedores.0.logo', $sol->fresh()->logo);
        $respuesta = $this->consultar("vendedores/{$sol->id}/logo")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame([512, 512], array_slice(getimagesize($respuesta->baseResponse->getFile()->getPathname()), 0, 2));
    }

    /** Un pedido confirmado en la tienda, como lo manda la tienda. */
    private function pedidoTienda(array $mas = []): array
    {
        return $mas + [
            'numero' => 'T-0001',
            'cliente_nombre' => 'ana pérez',
            'cliente_celular' => '71234567',
            'que_es' => 'T-0001: 2 Polera roja (M); 1 Funda',
            'remitente_nombre' => 'Mi Tienda',
            'remitente_telefono' => '+59170000055',
        ];
    }

    public function test_un_pedido_de_la_tienda_queda_por_traer_una_sola_vez(): void
    {
        $this->consultar('pedidos', $this->pedidoTienda())
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['pedido' => ['numero' => 'T-0001', 'estado' => 'por_traer', 'codigo' => null, 'paquete' => null]]);

        $tienda = Vendedor::query()->where('telefono', '+59170000055')->sole();
        $pedido = PedidoVendedor::query()->sole();
        $this->assertSame([$tienda->id, 'Ana Pérez', '+59171234567', 'T-0001: 2 Polera roja (M), 1 Funda', 'T-0001'],
            [$pedido->vendedor_id, $pedido->destinatario_nombre, $pedido->destinatario_telefono, $pedido->descripcion, $pedido->tienda_pedido]);

        // La tienda lo reintenta (o lo corrige): se pone al día, no se repite
        $this->consultar('pedidos', $this->pedidoTienda(['cliente_nombre' => 'Ana Pérez Rojas']))->assertOk();
        $this->assertSame('Ana Pérez Rojas', PedidoVendedor::query()->sole()->destinatario_nombre);

        // En la oficina se trae como los de cualquier vendedor
        $this->assertArrayHasKey($tienda->id, PedidosVendedor::vendedoresConPedidos());
    }

    public function test_un_pedido_sin_datos_dice_lo_que_falta_y_sin_clave_no_entra(): void
    {
        $this->consultar('pedidos', $this->pedidoTienda(['numero' => 'hola', 'cliente_celular' => '123']))
            ->assertStatus(422)
            ->assertJsonStructure(['errores' => ['numero', 'celular']]);
        $this->consultar('pedidos', $this->pedidoTienda(), clave: null)->assertForbidden();
        $this->consultar('pedidos/quitar', ['numero' => 'T-0001'], clave: 'otra')->assertForbidden();

        $this->assertSame(0, PedidoVendedor::count());
    }

    public function test_cancelado_en_la_tienda_se_quita_si_sigue_por_traer(): void
    {
        $this->consultar('pedidos', $this->pedidoTienda())->assertOk();

        $this->consultar('pedidos/quitar', ['numero' => 't-0001'])
            ->assertOk()->assertExactJson(['pedido' => ['numero' => 'T-0001', 'estado' => 'quitado']]);
        $this->assertSame(0, PedidoVendedor::count());

        // Otra vez, o uno que nunca llegó: no hay nada que quitar
        $this->consultar('pedidos/quitar', ['numero' => 'T-0001'])
            ->assertOk()->assertExactJson(['pedido' => ['numero' => 'T-0001', 'estado' => 'no_esta']]);
    }

    public function test_uno_ya_registrado_no_se_cambia_ni_se_quita(): void
    {
        $this->consultar('pedidos', $this->pedidoTienda())->assertOk();
        $pedido = PedidoVendedor::query()->sole();
        $paquete = $this->paquete(['remitente_telefono' => '70000055', 'destinatario_nombre' => 'Ana Pérez']);
        PedidosVendedor::registrar($pedido->id, $paquete, 'x');

        $registrado = ['numero' => 'T-0001', 'estado' => 'registrado', 'codigo' => $paquete->codigo, 'paquete' => [
            'clave' => 'oficina', 'titulo' => 'Lo esperamos en la oficina', 'entregado_at' => null,
            'seguimiento' => route('seguimiento.paquete', ['codigo' => $paquete->codigo]),
        ]];
        $this->consultar('pedidos', $this->pedidoTienda(['cliente_nombre' => 'Otra Persona']))
            ->assertOk()->assertExactJson(['pedido' => $registrado]);
        $this->assertSame('Ana Pérez', $pedido->fresh()->destinatario_nombre);

        $this->consultar('pedidos/quitar', ['numero' => 'T-0001'])->assertOk()->assertExactJson(['pedido' => $registrado]);
        $this->assertSame(1, PedidoVendedor::count());
    }

    public function test_la_tienda_no_pasa_del_maximo_de_pedidos_por_traer(): void
    {
        $tienda = Vendedor::anotar('+59170000055', 'Mi Tienda');
        foreach (range(1, PedidosVendedor::MAXIMO) as $n) {
            PedidosVendedor::agregar($tienda, ['nombre' => "Cliente {$n}", 'celular' => '7' . str_pad((string) $n, 7, '0', STR_PAD_LEFT), 'que_es' => 'Caja']);
        }

        $this->consultar('pedidos', $this->pedidoTienda())->assertStatus(422)->assertJsonStructure(['errores' => ['general']]);
    }

    public function test_la_tienda_trae_como_van_sus_pedidos(): void
    {
        $this->consultar('pedidos', $this->pedidoTienda())->assertOk();
        $this->consultar('pedidos', $this->pedidoTienda(['numero' => 'T-0002', 'que_es' => 'T-0002: 1 Gorra']))->assertOk();
        $this->consultar('pedidos', $this->pedidoTienda(['numero' => 'T-0003', 'que_es' => 'T-0003: 1 Reloj']))->assertOk();

        $porNumero = PedidoVendedor::query()->get()->keyBy('tienda_pedido');
        $enOficina = $this->paquete(['remitente_telefono' => '70000055']);
        PedidosVendedor::registrar($porNumero['T-0002']->id, $enOficina, 'x');
        $entregado = $this->paquete(['remitente_telefono' => '70000055'], ['estado' => 'entregado', 'fecha_entrega' => now()]);
        PedidosVendedor::registrar($porNumero['T-0003']->id, $entregado, 'x');

        $pedidos = $this->consultar('pedidos/estado', ['numeros' => ['T-0001', 't-0002', 'T-0003', 'T-0099', 'no es número']])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->json('pedidos');

        $this->assertSame(['T-0001', 'T-0002', 'T-0003', 'T-0099'], array_column($pedidos, 'numero'));
        $this->assertSame(['por_traer', 'registrado', 'registrado', 'no_esta'], array_column($pedidos, 'estado'));
        $this->assertSame([$enOficina->codigo, 'oficina', 'Lo esperamos en la oficina'],
            [$pedidos[1]['codigo'], $pedidos[1]['paquete']['clave'], $pedidos[1]['paquete']['titulo']]);
        $this->assertSame(['entregado', $entregado->fecha_entrega->toAtomString()],
            [$pedidos[2]['paquete']['clave'], $pedidos[2]['paquete']['entregado_at']]);
        $this->assertSame(route('seguimiento.paquete', ['codigo' => $entregado->codigo]), $pedidos[2]['paquete']['seguimiento']);

        $this->consultar('pedidos/estado', ['numeros' => ['T-0001']], clave: null)->assertForbidden();
    }

    public function test_lo_registrado_de_la_tienda_no_se_olvida_a_los_30_dias(): void
    {
        $this->consultar('pedidos', $this->pedidoTienda())->assertOk();
        $this->consultar('pedidos', $this->pedidoTienda(['numero' => 'T-0002', 'que_es' => 'T-0002: 1 Gorra']))->assertOk();
        $registrado = PedidoVendedor::query()->where('tienda_pedido', 'T-0001')->sole();
        PedidosVendedor::registrar($registrado->id, $this->paquete(['remitente_telefono' => '70000055']), 'x');

        Carbon::setTestNow(now()->addDays(31));
        PedidosVendedor::olvidarViejos();
        Carbon::setTestNow();

        // El registrado queda (la tienda lo sigue); el que nadie trajo en 30 días, no
        $this->assertSame(['T-0001'], PedidoVendedor::query()->pluck('tienda_pedido')->all());
    }
}
