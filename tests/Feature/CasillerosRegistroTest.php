<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Filament\Resources\PackageResource\Pages\EditPackage;
use App\Models\Casillero;
use App\Models\Package;
use App\Services\Casilleros;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El casillero automático al registrar (19 de noviembre): con el mueble armado, cada paquete viene en "Automático"
 * y el sistema le elige uno (App\Services\Casilleros); "Está lleno" lo pasa al siguiente; al guardar se reparte en
 * fila y el aviso dice dónde guardar cada uno. Sin el mueble armado, el registro sigue como siempre.
 */
class CasillerosRegistroTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 09:00:00');
        config(['encarbox.imprimir_al_registrar' => false, 'encarbox.whatsapp_api_enabled' => false, 'encarbox.whatsapp_enabled' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Filas A y B, 3 columnas, PISO y 5 lugares por casillero. */
    private function armar(): void
    {
        $this->actingAs($this->usuario('admin', ['name' => 'Franz']));
        Casilleros::armar(['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO']);
    }

    private function paqueteDelFormulario(string $nombre, string $celular, array $mas = []): array
    {
        return $mas + [
            'destinatario_nombre' => $nombre,
            'destinatario_telefono' => $celular,
            'descripcion' => 'Caja',
            'bultos' => 1,
            'costo_almacenaje' => 3,
            'estado_recepcion' => 'buen_estado',
        ];
    }

    /**
     * El formulario con estos paquetes: el primero va en el que trae vacío, los demás con "Agregar otro paquete".
     *
     * @return array{0: Testable, 1: array<int, string>}
     */
    private function formulario(array $paquetes): array
    {
        $pagina = Livewire::test(CreatePackage::class);
        $claves = [array_key_first($pagina->get('data.paquetes'))];

        for ($i = 1; $i < count($paquetes); $i++) {
            $pagina->call('mountFormComponentAction', 'data.paquetes', 'add')->call('callMountedFormComponentAction');
            $claves = array_keys($pagina->get('data.paquetes'));
        }

        $datos = ['remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '70000099', 'paquetes' => []];

        foreach (array_values($paquetes) as $i => $paquete) {
            $datos['paquetes'][$claves[$i]] = $paquete + ['ubicacion' => $pagina->get("data.paquetes.{$claves[$i]}.ubicacion")];
        }

        return [$pagina->fillForm($datos), $claves];
    }

    public function test_sin_el_mueble_armado_se_escribe_como_siempre(): void
    {
        $this->actingAs($this->usuario('cajero'));
        [$pagina] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001', ['ubicacion' => 'b-12'])]);

        $pagina->assertDontSee('Automático')->call('create')->assertHasNoFormErrors();

        // Tal cual: todavía no hay mueble que diga cómo se escribe
        $this->assertSame('b-12', Package::sole()->ubicacion);
    }

    public function test_viene_en_automatico_y_dice_por_que(): void
    {
        $this->armar();
        $this->actingAs($this->usuario('cajero'));

        [$pagina, $claves] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001')]);

        $this->assertSame(Casilleros::AUTOMATICO, $pagina->get("data.paquetes.{$claves[0]}.ubicacion"));
        $pagina
            ->assertSee('Automático: A1')
            ->assertSee('Va a A1, el primero con lugar. Con este, 1 de 5.')
            ->assertSee('María Fernández · A1')
            // En su lista, A1 sin contarlo a él mismo: vacío (no "quedan 4")
            ->assertSee('A1 · vacío')
            ->assertDontSee('A1 · quedan 4')
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified('Paquete registrado. Código: ' . Package::sole()->codigo);

        $this->assertSame('A1', Package::sole()->ubicacion);
    }

    public function test_un_recibo_se_reparte_entero_y_el_aviso_dice_donde_guardarlos(): void
    {
        $this->armar();
        // María ya tiene uno esperando en B2
        $this->paquete(['ubicacion' => 'B2', 'destinatario_telefono' => '+59170000001']);
        $this->actingAs($this->usuario('cajero'));

        [$pagina] = $this->formulario([
            $this->paqueteDelFormulario('María Fernández', '70000001'),
            $this->paqueteDelFormulario('Juan Rojas', '70000002', ['costo_almacenaje' => 5]),
            $this->paqueteDelFormulario('Pedro Vargas', '70000003'),
        ]);

        // María con su otro paquete; Juan (un contenedor, 2 lugares) y Pedro con el resto del recibo, mientras entren
        $pagina
            ->assertSee('Va a B2, junto a su otro paquete. Con este, 2 de 5.')
            ->assertSee('Va a B2, con el paquete anterior de este recibo. Con este, 4 de 5.')
            ->assertSee('Va a B2, con el paquete anterior de este recibo. Con este, 5 de 5.')
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(['B2', 'B2', 'B2', 'B2'], Package::query()->orderBy('id')->pluck('ubicacion')->all());
        $aviso = collect(session('filament.notifications'))->last();
        $this->assertSame('Recibo ' . Package::query()->orderByDesc('id')->value('lote') . ' registrado: 3 paquetes', $aviso['title']);
        $this->assertSame('Guárdalos: B2 → María, Juan y Pedro.', $aviso['body']);
    }

    public function test_esta_lleno_lo_pasa_al_siguiente_y_se_puede_deshacer(): void
    {
        $this->armar();
        $this->actingAs($this->usuario('cajero', ['name' => 'Ana']));

        [$pagina, $claves] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001')]);

        $pagina
            ->assertSee('A1 está lleno')
            ->callFormComponentAction("paquetes.{$claves[0]}.ubicacion", 'estaLleno', arguments: ['codigo' => 'A1'])
            ->assertNotified('A1 está lleno')
            ->assertSee('Automático: A2');

        // En el mueble se marca recién al guardar (si no se registra, no queda marcado)
        $this->assertNull(Casillero::query()->where('codigo', 'A1')->value('llena_at'));

        // "Deshacer", del aviso
        $pagina->dispatch('casillero-deshacer', codigo: 'A1')
            ->assertNotified('A1 vuelve a tener lugar')
            ->assertSee('Automático: A1');

        // Otra vez, y ahora se guarda: A1 queda marcado, por Ana
        $pagina->callFormComponentAction("paquetes.{$claves[0]}.ubicacion", 'estaLleno', arguments: ['codigo' => 'A1'])
            ->call('create')
            ->assertHasNoFormErrors();
        $a1 = Casillero::query()->where('codigo', 'A1')->sole();
        $this->assertNotNull($a1->llena_at);
        $this->assertSame('Ana', $a1->marcadoPor->name);
        $this->assertSame('A2', Package::sole()->ubicacion);
    }

    public function test_esta_lleno_vale_desde_ese_paquete_y_se_marca_con_lo_que_quedo_adentro(): void
    {
        // Tres paquetes chicos van a A1; en el segundo, la cajera ve que A1 ya no aguanta más
        $this->armar();
        $this->actingAs($this->usuario('cajero'));
        [$pagina, $claves] = $this->formulario([
            $this->paqueteDelFormulario('María Fernández', '70000001'),
            $this->paqueteDelFormulario('Juan Rojas', '70000002'),
            $this->paqueteDelFormulario('Pedro Vargas', '70000003'),
        ]);
        $pagina->assertSee(['María Fernández · A1', 'Juan Rojas · A1', 'Pedro Vargas · A1']);

        $pagina->callFormComponentAction("paquetes.{$claves[1]}.ubicacion", 'estaLleno', arguments: ['codigo' => 'A1'])
            // El primero se queda en A1; desde el segundo, a A2
            ->assertSee(['María Fernández · A1', 'Juan Rojas · A2', 'Pedro Vargas · A2']);

        // Un segundo toque rápido, con el botón viejo (que decía A1), no marca A2
        $pagina->callFormComponentAction("paquetes.{$claves[1]}.ubicacion", 'estaLleno', arguments: ['codigo' => 'A1'])
            ->assertSee(['Juan Rojas · A2', 'Pedro Vargas · A2']);

        $pagina->call('create')->assertHasNoFormErrors();
        $this->assertSame(['A1', 'A2', 'A2'], Package::query()->orderBy('id')->pluck('ubicacion')->all());

        // A1 queda marcado con María adentro: cuando ella retira el suyo, vuelve a ofrecerse solo
        $estado = Casilleros::estado()['casilleros'];
        $this->assertTrue($estado['A1']['marcado']);
        $this->assertFalse($estado['A2']['marcado']);
        Package::query()->where('destinatario_nombre', 'María Fernández')->update(['estado' => 'entregado']);
        $this->assertFalse(Casilleros::estado()['casilleros']['A1']['marcado']);
    }

    public function test_esta_lleno_sobre_uno_elegido_a_mano_vuelve_a_automatico(): void
    {
        $this->armar();
        $this->actingAs($this->usuario('cajero'));

        [$pagina, $claves] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001', ['ubicacion' => 'B3'])]);

        $pagina->callFormComponentAction("paquetes.{$claves[0]}.ubicacion", 'estaLleno', arguments: ['codigo' => 'B3']);

        $this->assertSame(Casilleros::AUTOMATICO, $pagina->get("data.paquetes.{$claves[0]}.ubicacion"));
        $pagina->call('create')->assertHasNoFormErrors();
        $this->assertSame('A1', Package::sole()->ubicacion);
        $this->assertNotNull(Casillero::query()->where('codigo', 'B3')->value('llena_at'));
    }

    public function test_lo_elegido_a_mano_se_guarda_aunque_este_lleno(): void
    {
        $this->armar();
        Casilleros::marcarLleno('B1');
        $this->actingAs($this->usuario('cajero'));

        [$pagina] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001', ['ubicacion' => 'B1'])]);

        $pagina
            ->assertSee('Lo elegiste tú. Fíjate que entre: B1 ya está lleno.')
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('B1', Package::sole()->ubicacion);
    }

    public function test_solo_se_guarda_un_casillero_de_la_lista(): void
    {
        $this->armar();
        Casilleros::ajustarCasillero('A2', null, false);
        $this->actingAs($this->usuario('cajero'));

        foreach (['Z99', 'A2', 'cualquier cosa'] as $armado) {
            [$pagina, $claves] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001', ['ubicacion' => $armado])]);

            $pagina->call('create')->assertHasFormErrors(["paquetes.{$claves[0]}.ubicacion"]);
        }

        $this->assertSame(0, Package::count());
    }

    public function test_lo_voluminoso_sin_casillero_vacio_va_a_piso(): void
    {
        $this->armar();
        foreach (['A1', 'A2', 'A3', 'B1', 'B2', 'B3'] as $codigo) {
            $this->paquete(['ubicacion' => $codigo, 'destinatario_telefono' => '+59170000009']);
        }
        $this->actingAs($this->usuario('cajero'));

        [$pagina] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001', ['costo_almacenaje' => 7])]);

        $pagina->assertSee('Es voluminoso y no queda un casillero vacío: va a PISO.')->call('create')->assertHasNoFormErrors();
        $this->assertSame('PISO', Package::query()->where('destinatario_nombre', 'María Fernández')->value('ubicacion'));
    }

    public function test_sin_ningun_lugar_no_se_guarda(): void
    {
        // Todo ocupado y sin un otro lugar que se use (el panel no deja apartar el último: aquí se fuerza en la base)
        $this->armar();
        foreach (['A1', 'A2', 'A3', 'B1', 'B2', 'B3'] as $codigo) {
            $this->paquete(['ubicacion' => $codigo, 'destinatario_telefono' => '+59170000009']);
        }
        Casillero::query()->where('tipo', Casillero::OTRO)->update(['activo' => false]);
        $this->actingAs($this->usuario('cajero'));

        [$pagina, $claves] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001', ['costo_almacenaje' => 7])]);

        $pagina
            ->assertSee('No queda lugar en los casilleros. Elige uno de la lista.')
            ->call('create')
            ->assertHasFormErrors(["paquetes.{$claves[0]}.ubicacion"]);

        $this->assertSame(0, Package::query()->where('destinatario_nombre', 'María Fernández')->count());
    }

    public function test_esta_lleno_y_deshacer_revisan_el_permiso_en_cada_pedido(): void
    {
        // A Ana le cambian el rol con el registro abierto: lo que pida después ya no pasa
        $this->armar();
        Casilleros::marcarLleno('B3');
        $ana = $this->usuario('cajero', ['name' => 'Ana']);
        $this->actingAs($ana);
        [$pagina, $claves] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001')]);
        [$otra] = $this->formulario([$this->paqueteDelFormulario('Juan Rojas', '70000002')]);

        $ana->syncRoles(['repartidor']);

        $pagina->call('mountFormComponentAction', "data.paquetes.{$claves[0]}.ubicacion", 'estaLleno')->assertForbidden();
        $this->assertNull(Casillero::query()->where('codigo', 'A1')->value('llena_at'));

        $otra->dispatch('casillero-deshacer', codigo: 'B3')->assertForbidden();
        $this->assertNotNull(Casillero::query()->where('codigo', 'B3')->value('llena_at'));
    }

    public function test_si_otro_se_adelanto_el_aviso_lo_dice(): void
    {
        $this->armar();
        $this->actingAs($this->usuario('cajero'));
        [$pagina] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001', ['bultos' => 5])]);
        $pagina->assertSee('Automático: A1');

        // Mientras tanto, otra persona registró uno en A1
        $this->paquete(['ubicacion' => 'A1', 'destinatario_telefono' => '+59170000009']);

        $pagina->call('create')->assertHasNoFormErrors();

        $this->assertSame('A2', Package::query()->where('destinatario_nombre', 'María Fernández')->value('ubicacion'));
        $this->assertSame(
            'Guárdalo: A2 → María. Ojo: María va a A2, no a A1 como decía la pantalla.',
            collect(session('filament.notifications'))->last()['body'],
        );
    }

    public function test_sin_ojo_si_el_cambio_vino_con_el_mismo_pedido(): void
    {
        // La tarifa cambia junto con "Crear" (sin salir del campo): el casillero cambia sin que la pantalla lo haya
        // mostrado, y eso no es que "otro se adelantó"
        $this->armar();
        $this->paquete(['ubicacion' => 'A1', 'destinatario_telefono' => '+59170000009']);
        $this->actingAs($this->usuario('cajero'));
        [$pagina, $claves] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001')]);
        $pagina->assertSee('Automático: A1');

        $pagina->set("data.paquetes.{$claves[0]}.costo_almacenaje", 7)->call('create')->assertHasNoFormErrors();

        $this->assertSame('A2', Package::query()->where('destinatario_nombre', 'María Fernández')->value('ubicacion'));
        $this->assertSame('Guárdalo: A2 → María.', collect(session('filament.notifications'))->last()['body']);
    }

    public function test_el_modo_queda_como_estaba_al_abrir_el_registro(): void
    {
        // Con el registro abierto, un administrador apaga el automático: la lista sigue y se guarda bien
        $this->armar();
        $this->actingAs($this->usuario('cajero'));
        [$pagina] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001')]);

        Casilleros::guardarConfig(['encendido' => false]);

        $pagina->assertSee('Automático: A1')->call('create')->assertHasNoFormErrors();
        $this->assertSame('A1', Package::sole()->ubicacion);

        // Y el próximo registro ya abre con el casillero escrito
        [$otra] = $this->formulario([$this->paqueteDelFormulario('Juan Rojas', '70000002', ['ubicacion' => 'b-2'])]);
        $otra->assertDontSee('Automático')->call('create')->assertHasNoFormErrors();
        $this->assertSame('B2', Package::query()->where('destinatario_nombre', 'Juan Rojas')->value('ubicacion'));
    }

    public function test_con_el_automatico_apagado_lo_escrito_se_guarda_bien_escrito(): void
    {
        $this->armar();
        Casilleros::guardarConfig(['encendido' => false]);
        $this->actingAs($this->usuario('cajero'));

        [$pagina] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001', ['ubicacion' => 'b-2'])]);

        $pagina->assertDontSee('Automático')->call('create')->assertHasNoFormErrors();
        $this->assertSame('B2', Package::sole()->ubicacion);
    }

    public function test_en_editar_el_casillero_no_se_cambia_con_el_mueble_armado(): void
    {
        $this->armar();
        $paquete = $this->paquete(['ubicacion' => 'A1', 'estado' => 'pendiente', 'estado_recepcion' => 'buen_estado']);

        Livewire::test(EditPackage::class, ['record' => $paquete->getRouteKey()])
            ->assertSee('Para cambiarlo, usa «Cambiar casillero»')
            ->fillForm(['ubicacion' => 'B3', 'descripcion' => 'Caja grande'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['A1', 'Caja grande'], [$paquete->fresh()->ubicacion, $paquete->fresh()->descripcion]);
    }
}
