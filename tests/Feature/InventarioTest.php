<?php

namespace Tests\Feature;

use App\Filament\Pages\Inventario as PantallaInventario;
use App\Models\Bitacora;
use App\Models\Incidencia;
use App\Models\Inventario;
use App\Models\InventarioLectura;
use App\Models\Package;
use App\Models\User;
use App\Services\Casilleros;
use App\Services\Inventarios;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El inventario de la oficina (28 de noviembre): se escanean los talones casillero por casillero y el sistema dice qué
 * está bien, qué está en otro casillero, qué falta y qué no debería estar ahí. Nada cambia sin confirmarlo: «Pasar a»
 * es «Cambiar casillero», con su bitácora.
 */
class InventarioTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-28 17:12:00');
        config(['encarbox.imprimir_al_registrar' => false, 'encarbox.impresion' => 'cola']);
        $this->admin = $this->usuario('admin', ['name' => 'Ana Pérez']);
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function armado(): void
    {
        Casilleros::armar(['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO']);
    }

    private function en(string $casillero, string $nombre = 'María Fernández', array $columnas = []): Package
    {
        return $this->paquete(['ubicacion' => $casillero, 'destinatario_nombre' => $nombre], $columnas);
    }

    private function talon(Package $paquete): string
    {
        return 'REF-' . str_pad((string) $paquete->id, 4, '0', STR_PAD_LEFT);
    }

    public function test_cada_talon_dice_que_es(): void
    {
        $this->armado();
        $bien = $this->en('B1', 'María Fernández');
        $otro = $this->en('A3', 'Pedro Gómez');
        $entregado = $this->en('B1', 'Carla Vargas');
        $entregado->forceFill(['estado' => 'entregado', 'fecha_entrega' => now()->subDays(3), 'entregado_por' => $this->admin->id])->save();
        $enRuta = $this->en('B2', 'Luis Rojas', ['domicilio' => true, 'domicilio_estado' => 'en_ruta']);

        $inventario = Inventarios::empezar(Inventarios::FILA, 'B');
        $this->assertSame('B1', $inventario->actual);
        $this->assertSame(['B1', 'B2', 'B3'], Inventarios::casilleros($inventario));

        $r = Inventarios::leer($inventario, $this->talon($bien), 'B1');
        $this->assertSame(Inventarios::OK, $r['resultado']);
        $this->assertStringContainsString('María F.: bien, en B1', $r['mensaje']);

        $r = Inventarios::leer($inventario, $this->talon($otro), 'B1');
        $this->assertSame(Inventarios::OTRO, $r['resultado']);
        $this->assertStringContainsString('el sistema decía A3', $r['mensaje']);

        $r = Inventarios::leer($inventario, $this->talon($entregado), 'B1');
        $this->assertSame(Inventarios::REVISAR, $r['resultado']);
        $this->assertStringContainsString('figura entregado el 25 de noviembre por Ana', $r['mensaje']);

        $r = Inventarios::leer($inventario, $this->talon($enRuta), 'B1');
        $this->assertSame(Inventarios::REVISAR, $r['resultado']);
        $this->assertStringContainsString('figura en ruta', $r['mensaje']);

        // El mismo talón otra vez: no se anota dos veces
        $this->assertSame('repetido', Inventarios::leer($inventario, $this->talon($bien), 'B1')['resultado']);

        // Un talón de antes del #1001 (los de prueba se borraron) y el QR de otro negocio
        $r = Inventarios::leer($inventario, 'REF-0018', 'B1');
        $this->assertSame(Inventarios::REVISAR, $r['resultado']);
        $this->assertStringContainsString('#0018', $r['mensaje']);
        $this->assertSame('ajeno', Inventarios::leer($inventario, 'https://tienda.example/p', 'B1')['resultado']);
        $this->assertSame('ajeno', Inventarios::leer($inventario, 'PEDIDO-' . $this->talon($bien), 'B1')['resultado']);

        // Un lector USB con el teclado en inglés escribe «REF'0001»: desde el teclado se entiende
        $this->assertSame('repetido', Inventarios::leer($inventario, str_replace('-', "'", $this->talon($bien)), 'B1', true)['resultado']);

        $this->assertSame(5, InventarioLectura::query()->count());
        // Escanear no cambia nada
        $this->assertSame('A3', $otro->fresh()->ubicacion);
        $this->assertSame(0, Bitacora::query()->where('area', 'paquetes')->count());
    }

    public function test_lo_que_va_en_ruta_no_se_espera_y_un_casillero_de_otra_fila_no_vale(): void
    {
        $this->armado();
        $this->en('B1');
        $this->en('B2', 'Luis Rojas', ['domicilio' => true, 'domicilio_estado' => 'en_ruta']);
        $this->en('B3', 'Rosa Quispe', ['domicilio' => true, 'domicilio_estado' => 'programado']);
        $this->en('A1');

        $inventario = Inventarios::empezar(Inventarios::FILA, 'B');

        // El que espera su domicilio sí está en la oficina; el que va en ruta, no
        $this->assertCount(2, Inventarios::esperados($inventario));

        $this->expectException(InvalidArgumentException::class);
        Inventarios::leer($inventario, 'REF-0001', 'A1');
    }

    public function test_listo_pasa_al_siguiente_y_terminar_guarda_lo_que_falta(): void
    {
        $this->armado();
        $b1 = $this->en('B1', 'María Fernández');
        $falta = $this->en('B1', 'Rosa Quispe');
        $movido = $this->en('B2', 'Juan Pérez');
        $sinRevisar = $this->en('B3', 'Luis Rojas');

        $inventario = Inventarios::empezar(Inventarios::FILA, 'B');
        Inventarios::leer($inventario, $this->talon($b1), 'B1');
        $this->assertSame('B2', Inventarios::listo($inventario));

        // En B2, Juan, que es de ahí
        Inventarios::leer($inventario->refresh(), $this->talon($movido), 'B2');
        $estado = Inventarios::estadoDe($inventario->refresh());
        $this->assertSame('falta', $estado['casilleros']['B1']['como']);
        $this->assertSame('ahora', $estado['casilleros']['B2']['como']);
        $this->assertSame('pendiente', $estado['casilleros']['B3']['como']);
        $this->assertSame(2, $estado['encontrados']);
        $this->assertSame(4, $estado['esperados']);

        Inventarios::terminar($inventario);
        $resumen = Inventarios::resumenDe($inventario->refresh());

        // B3 no se revisó: lo de ahí no falta, queda «sin revisar»
        $this->assertSame([$falta->id], array_column($resumen['falta'], 'id'));
        $this->assertSame(['B3' => 1], $resumen['sin_revisar']);
        $this->assertSame(2, $resumen['cuentas']['encontrados']);
        $this->assertSame(1, $resumen['cuentas']['falta']);
        $this->assertStringContainsString('Debería estar en B1', $resumen['falta'][0]['detalle']);
        $this->assertNull(Inventarios::abierto());
        $this->assertNotNull($sinRevisar->fresh());
    }

    public function test_pasar_a_cambia_el_casillero_con_su_talon_y_su_bitacora(): void
    {
        $this->armado();
        $paquete = $this->en('A3', 'Pedro Gómez');
        $inventario = Inventarios::empezar(Inventarios::CASILLERO, 'B1');
        Inventarios::leer($inventario, $this->talon($paquete), 'B1');
        $lectura = InventarioLectura::query()->sole();

        Livewire::test(PantallaInventario::class)
            ->assertSee('Está aquí, pero el sistema decía A3.')
            ->mountAction('pasar', ['lectura' => $lectura->id])
            ->assertActionDataSet(['reimprimir' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified("{$paquete->codigo} pasó a B1");

        $this->assertSame('B1', $paquete->fresh()->ubicacion);
        $this->assertNotNull($lectura->fresh()->corregido_at);
        $this->assertSame(1, Bitacora::query()->where('area', 'paquetes')->count());
        // El talón nuevo, a la impresora de la oficina
        $this->assertDatabaseCount('impresiones', 1);

        // Ya corregido: «Pasar a» no se ofrece otra vez
        Livewire::test(PantallaInventario::class)
            ->assertSee('Pasado a B1')
            ->mountAction('pasar', ['lectura' => $lectura->id])
            ->assertNotified('Ese paquete ya no se puede pasar');
    }

    public function test_la_pantalla_escanea_en_continuo_y_sigue_con_el_siguiente(): void
    {
        $this->armado();
        $paquete = $this->en('A1', 'María Fernández');
        $this->en('A2', 'Juan Pérez');

        $pantalla = Livewire::test(PantallaInventario::class)
            ->assertSee('Empezar inventario')
            ->mountAction('empezar')
            ->setActionData(['alcance' => Inventarios::FILA, 'fila' => 'A'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSee('Casillero A1')
            ->assertSee('El sistema espera 1');

        $r = $pantalla->call('escaneado', $this->talon($paquete))->effects['returns'][0];
        $this->assertTrue($r['ok']);
        $this->assertSame('ok', $r['resultado']);
        $this->assertSame(['casillero' => 'A1', 'cuenta' => '1 de 1', 'siguiente' => 'A2'], $r['contexto']);

        $pantalla->assertSee('#' . str_pad((string) $paquete->id, 4, '0', STR_PAD_LEFT) . ' · María F.');

        // Un QR ajeno no es un error del pedido: ok false, con su mensaje
        $r = $pantalla->call('escaneado', 'https://tienda.example')->effects['returns'][0];
        $this->assertFalse($r['ok']);

        // «Listo con A1 · seguir con A2», sin cerrar la cámara
        $c = $pantalla->call('listo')->effects['returns'][0];
        $this->assertSame('A2', $c['casillero']);
        $pantalla->assertSee('Casillero A2');

        // Escribir el número del talón, como lo dice el adhesivo
        $pantalla->set('escrito', '#' . ($paquete->id + 1))->call('anotarEscrito')->assertSee('Juan P.: bien, en A2.');

        $pantalla->callAction('terminar')->assertSee('Inventario terminado')->assertSee('Todo en su lugar.');
        $this->assertNotNull(Inventario::query()->sole()->terminado_at);
    }

    public function test_sin_el_mueble_es_de_toda_la_oficina(): void
    {
        $uno = $this->paquete(['ubicacion' => 'Estante 2']);
        $dos = $this->paquete(['ubicacion' => '']);

        try {
            Inventarios::empezar(Inventarios::FILA, 'A');
            $this->fail('Dejó empezar una fila sin el mueble');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Sin el mueble armado, el inventario es de toda la oficina.', $e->getMessage());
        }

        $inventario = Inventarios::empezar(Inventarios::TODO);
        $this->assertNull($inventario->actual);
        $this->assertSame(Inventarios::OK, Inventarios::leer($inventario, $this->talon($uno), null)['resultado']);

        Livewire::test(PantallaInventario::class)->assertSee('Toda la oficina')->assertSee('Falta escanearlo');

        Inventarios::terminar($inventario);
        $this->assertSame([$dos->id], array_column(Inventarios::resumenDe($inventario->refresh())['falta'], 'id'));
    }

    public function test_toda_la_oficina_con_el_mueble_cuenta_lo_que_no_tiene_casillero(): void
    {
        $this->armado();
        $suelto = $this->paquete(['ubicacion' => 'Estante 2', 'destinatario_nombre' => 'Rosa Quispe']);
        $this->en('PISO', 'Luis Rojas');

        $inventario = Inventarios::empezar(Inventarios::TODO);
        $this->assertSame(['A1', 'A2', 'A3', 'B1', 'B2', 'B3', 'PISO'], Inventarios::casilleros($inventario));
        $this->assertSame(1, Inventarios::estadoDe($inventario)['fuera']);

        $r = Inventarios::leer($inventario, $this->talon($suelto), 'A1');
        $this->assertSame(Inventarios::OTRO, $r['resultado']);
        $this->assertStringContainsString('el sistema decía «ESTANTE 2»', $r['mensaje']);
    }

    public function test_uno_por_persona_y_cada_uno_sigue_el_suyo(): void
    {
        $this->armado();
        $paquete = $this->en('A1');
        Inventarios::empezar(Inventarios::FILA, 'A');

        try {
            Inventarios::empezar(Inventarios::FILA, 'B');
            $this->fail('Dejó empezar dos');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('sin terminar', $e->getMessage());
        }

        // Otra persona hace la fila B a la vez, y no ve el de Ana
        $caja = $this->usuario('cajero', ['name' => 'Diego Mamani']);
        $this->actingAs($caja);
        $this->assertNull(Inventarios::abierto());
        Livewire::test(PantallaInventario::class)->assertSee('Empezar inventario')->assertActionHidden('terminar');

        $suyo = Inventarios::empezar(Inventarios::FILA, 'B');
        $this->assertSame('B1', $suyo->actual);

        // «Pasar a» de una lectura del inventario sin terminar de Ana: no
        $this->actingAs($this->admin);
        Inventarios::leer(Inventarios::abierto(), $this->talon($paquete), 'A2');
        $this->actingAs($caja);
        Livewire::test(PantallaInventario::class)
            ->mountAction('pasar', ['lectura' => InventarioLectura::query()->sole()->id])
            ->assertNotified('Ese paquete ya no se puede pasar');
        $this->assertSame('A1', $paquete->fresh()->ubicacion);
    }

    public function test_el_repartidor_no_entra(): void
    {
        $this->actingAs($this->usuario('repartidor'));

        $this->get(PantallaInventario::getUrl())->assertForbidden();
    }

    public function test_caja_hace_el_inventario_y_lo_que_falta_se_anota_como_incidencia(): void
    {
        $this->armado();
        $falta = $this->en('A1', 'Rosa Quispe');
        $caja = $this->usuario('cajero', ['name' => 'Diego Mamani']);
        $this->actingAs($caja);

        $this->get(PantallaInventario::getUrl())->assertOk()->assertSee('Revisa que cada paquete esté donde dice el sistema');

        $inventario = Inventarios::empezar(Inventarios::CASILLERO, 'A1');
        Inventarios::terminar($inventario);

        Livewire::withQueryParams(['ver' => $inventario->id])
            ->test(PantallaInventario::class)
            ->assertSee('Inventario terminado')
            ->assertSee('Ver el paquete')
            ->mountAction('anotarIncidencia', ['paquete' => $falta->id])
            ->assertActionDataSet(['tipo' => 'perdido', 'aviso' => 'personal'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Incidencia anotada');

        $this->assertSame(1, Incidencia::query()->count());

        // En la pantalla de inicio, cuándo se revisó cada fila y el inventario anterior
        $this->actingAs($this->admin);
        Livewire::withQueryParams([])
            ->test(PantallaInventario::class)
            ->assertSee('Última vez que se revisó')
            ->assertSee('A1 · Diego Mamani');
        // Un solo casillero no cuenta para su fila
        $this->assertSame(['A' => null, 'B' => null], Inventarios::ultimoPorFila());
    }

    public function test_descartar_borra_lo_escaneado(): void
    {
        $this->armado();
        $paquete = $this->en('A1');
        $inventario = Inventarios::empezar(Inventarios::FILA, 'A');
        Inventarios::leer($inventario, $this->talon($paquete), 'A1');

        Livewire::test(PantallaInventario::class)->callAction('descartar');

        $this->assertSame(0, Inventario::query()->count());
        $this->assertSame(0, InventarioLectura::query()->count());
    }

    public function test_lo_de_hace_mas_de_un_ano_se_borra(): void
    {
        $viejo = Inventarios::empezar(Inventarios::TODO);
        Inventarios::terminar($viejo);
        $viejo->forceFill(['terminado_at' => now()->subDays(400)])->save();

        Inventarios::terminar(Inventarios::empezar(Inventarios::TODO));

        $this->assertSame(1, Inventario::query()->count());
    }

    public function test_la_ventana_de_la_camara_va_en_continuo(): void
    {
        $this->armado();
        Inventarios::empezar(Inventarios::FILA, 'A');

        $html = $this->get(PantallaInventario::getUrl())->assertOk()->getContent();

        $this->assertStringContainsString('js/escanear-talon.js', $html);
        $this->assertStringContainsString('escanearTalon(JSON.parse(', $html);
        $this->assertStringContainsString('continuo', $html);
        // El contexto de la cámara va bien escrito en el botón (con «@js» dentro de un componente quedaría tal cual)
        $this->assertStringNotContainsString('@js', $html);
        $this->assertStringContainsString("\$dispatch('eb-escanear', JSON.parse(", $html);
    }
}
