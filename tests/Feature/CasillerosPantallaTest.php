<?php

namespace Tests\Feature;

use App\Filament\Pages\Casilleros as PantallaCasilleros;
use App\Filament\Pages\EntregaPaquete;
use App\Filament\Resources\PackageResource\Pages\ListPackages;
use App\Filament\Resources\PackageResource\Pages\PaquetesEnOficina;
use App\Models\Bitacora;
use App\Models\Casillero;
use App\Models\Package;
use App\Models\User;
use App\Services\Casilleros;
use App\Support\VistaPaquetes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * La pantalla Casilleros (19 de noviembre): el mueble con lo que ocupa cada casillero, armarlo (solo
 * administradores), lo que tiene cada uno con "Está lleno" y "Cambiar casillero", el buscador y las etiquetas. Y lo
 * de los casilleros en Paquetes ("Cambiar casillero", el filtro exacto) y en Entregar paquete.
 */
class CasillerosPantallaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 09:00:00');
        config(['encarbox.imprimir_al_registrar' => false]);
        $this->admin = $this->usuario('admin', ['name' => 'Franz']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function armado(): void
    {
        $this->actingAs($this->admin);
        Casilleros::armar(['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO']);
    }

    public function test_sin_armar_explica_que_falta_y_solo_el_administrador_arma(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(PantallaCasilleros::class)
            ->assertSee('Todavía no se armó el mueble')
            ->assertSee('Primero imprime las etiquetas')
            // Antes de armar ya se pueden imprimir (las del mueble de fábrica): se pegan y después se arma
            ->assertActionVisible('etiquetas')
            ->assertActionVisible('armar')
            ->assertActionHidden('ajustes');

        $this->actingAs($this->usuario('cajero'));
        Livewire::test(PantallaCasilleros::class)
            ->assertSee('Lo arma un administrador, con las etiquetas ya pegadas.')
            ->assertActionHidden('armar');
    }

    public function test_el_administrador_arma_el_mueble_viendo_antes_lo_que_va_a_pasar(): void
    {
        $this->paquete(['ubicacion' => 'b-2']);
        $this->paquete(['ubicacion' => 'Local 25']);
        $this->actingAs($this->admin);

        Livewire::test(PantallaCasilleros::class)
            ->mountAction('armar')
            ->setActionData(['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO', 'lugares' => 4])
            ->assertSee('El mueble queda con 6 casilleros, de A1 a B3, más PISO.')
            ->assertSee('Lo que no entra en ningún casillero va a PISO.')
            ->assertSee('1 paquete que espera tiene el casillero escrito de otra forma y pasa a su forma (b-2 → B2).')
            ->assertSee('1 paquete queda fuera de los casilleros (Local 25)')
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Casilleros armados');

        $this->assertSame(7, Casillero::query()->count());
        $this->assertSame(4, Casilleros::config()['lugares']);
        $this->assertTrue(Casilleros::activos());

        Livewire::test(PantallaCasilleros::class)
            ->assertSee(['A1', 'B3', '0/4', 'vacío', '1/4', 'PISO', 'Fuera de los casilleros', '«Local 25»'])
            ->assertActionVisible('ajustes')
            ->assertSee('Cambiar el mueble');
    }

    public function test_cambiar_el_mueble_no_quita_un_casillero_con_paquetes(): void
    {
        $this->armado();
        $this->paquete(['ubicacion' => 'B3']);

        Livewire::test(PantallaCasilleros::class)
            ->mountAction('armar')
            ->setActionData(['filas' => 'A B', 'columnas' => 2, 'otros' => 'PISO'])
            ->assertSee('No se puede quitar B3 mientras tenga paquetes: primero usa «Cambiar casillero».')
            ->callMountedAction()
            ->assertNotified('No se armó');

        $this->assertTrue(Casillero::query()->where('codigo', 'B3')->exists());
    }

    public function test_tocar_un_casillero_muestra_lo_que_tiene(): void
    {
        $this->armado();
        $maria = $this->paquete(['ubicacion' => 'A1', 'destinatario_nombre' => 'María Fernández', 'costo_almacenaje' => 5]);
        $juan = $this->paquete(['ubicacion' => 'A1', 'destinatario_nombre' => 'Juan'], ['domicilio' => true, 'domicilio_estado' => 'en_ruta', 'domicilio_repartidor_id' => $this->usuario('repartidor', ['name' => 'Luis'])->id]);
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(PantallaCasilleros::class)
            ->mountAction('verCasillero', ['codigo' => 'A1'])
            ->assertSee('3 de 5 lugares ocupados')
            ->assertSee(['#' . str_pad((string) $maria->id, 4, '0', STR_PAD_LEFT), 'María F.', 'ocupa 2 lugares'])
            ->assertSee(['Juan', 'en ruta con Luis'])
            ->assertSee('Está lleno')
            ->assertSee('Cambiar casillero');
    }

    public function test_esta_lleno_y_tiene_lugar_desde_la_pantalla(): void
    {
        $this->armado();
        $this->paquete(['ubicacion' => 'A1']);
        $this->actingAs($this->usuario('cajero', ['name' => 'Ana']));

        Livewire::test(PantallaCasilleros::class)
            ->call('marcarLleno', 'a1')
            ->assertNotified(\Filament\Notifications\Notification::make()->title('A1 quedó lleno')->body('Vuelve a tener lugar cuando salga uno de sus paquetes.')->success())
            ->assertSee('lleno a mano');

        // Sin paquetes en el sistema, la marca no se quita sola: el aviso lo dice
        Livewire::test(PantallaCasilleros::class)
            ->call('marcarLleno', 'A2')
            ->assertNotified(\Filament\Notifications\Notification::make()->title('A2 quedó lleno')->body('No tiene paquetes en el sistema: queda lleno hasta que toques «Tiene lugar», en Casilleros.')->success());

        $this->assertSame('Ana', Casillero::query()->where('codigo', 'A1')->sole()->marcadoPor->name);

        Livewire::test(PantallaCasilleros::class)
            ->mountAction('verCasillero', ['codigo' => 'A1'])
            ->assertSee('Lo marcó lleno Ana hoy a las 09:00.')
            ->call('tieneLugar', 'A1')
            ->assertNotified('A1 vuelve a tener lugar');

        $this->assertNull(Casillero::query()->where('codigo', 'A1')->value('llena_at'));
    }

    public function test_los_botones_de_la_ventana_llaman_bien_a_la_pagina(): void
    {
        // En los atributos de un componente (<x-filament::button>) Blade no entiende @js: quedaba escrito tal cual, el
        // navegador daba un error de sintaxis y "Está lleno" no hacía nada. Las pruebas que llaman al método no lo ven
        $this->armado();
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(PantallaCasilleros::class)
            ->mountAction('verCasillero', ['codigo' => 'A1'])
            ->assertSeeHtml('wire:click="marcarLleno(\'A1\')"')
            ->assertDontSeeHtml('@js(');

        Casilleros::marcarLleno('A1');

        Livewire::test(PantallaCasilleros::class)
            ->mountAction('verCasillero', ['codigo' => 'A1'])
            ->assertSeeHtml('wire:click="tieneLugar(\'A1\')"')
            ->assertDontSeeHtml('@js(');
    }

    public function test_cambiar_casillero_desde_la_pantalla(): void
    {
        $this->armado();
        $paquete = $this->paquete(['ubicacion' => 'A1']);
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(PantallaCasilleros::class)
            ->mountAction('cambiarCasillero', ['paquete' => $paquete->id])
            ->assertActionDataSet(['casillero' => 'A2', 'reimprimir' => true])
            ->setActionData(['casillero' => 'B1', 'anterior_lleno' => true, 'reimprimir' => false])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified($paquete->codigo . ' pasó a B1');

        $this->assertSame('B1', $paquete->fresh()->ubicacion);
        // A1 quedó vacío y marcado lleno a mano: sigue así hasta "Tiene lugar"
        $this->assertTrue(Casilleros::estado()['casilleros']['A1']['marcado']);
        $this->assertTrue(Bitacora::query()->where('descripcion', 'Cambió el casillero del paquete ' . $paquete->codigo)->exists());
    }

    public function test_cambiar_casillero_desde_piso_propone_algo_de_la_lista(): void
    {
        // Con todo lleno, al de PISO no le propone PISO (no está en la lista): propone algo que se pueda guardar
        $this->armado();
        foreach (['A1', 'A2', 'A3', 'B1', 'B2', 'B3'] as $codigo) {
            Casilleros::marcarLleno($codigo);
        }
        $paquete = $this->paquete(['ubicacion' => 'PISO']);
        $this->actingAs($this->usuario('cajero'));

        $pagina = Livewire::test(PantallaCasilleros::class)->mountAction('cambiarCasillero', ['paquete' => $paquete->id]);
        $this->assertNotSame('PISO', $pagina->get('mountedActionsData.0.casillero'));
        $pagina->setActionData(['reimprimir' => false])->callMountedAction()->assertHasNoActionErrors();
        $this->assertNotSame('PISO', $paquete->fresh()->ubicacion);
    }

    public function test_cambiar_casillero_reimprime_un_talon_por_bulto(): void
    {
        $this->armado();
        config(['encarbox.impresion' => 'cola']);
        $paquete = $this->paquete(['ubicacion' => 'A1', 'bultos' => 2, 'descripcion' => 'Ropa; Zapatos']);
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(PantallaCasilleros::class)
            ->mountAction('cambiarCasillero', ['paquete' => $paquete->id])
            ->setActionData(['casillero' => 'B1', 'reimprimir' => true])
            ->callMountedAction()
            ->assertNotified(\Filament\Notifications\Notification::make()
                ->title($paquete->codigo . ' pasó a B1')
                ->body('Sus 2 talones nuevos van a la impresora: pégalos encima de los viejos. Valen los que dicen B1.')
                ->success());

        $this->assertSame(1, \App\Models\Impresion::query()->count());

        // Sin reimprimir, nada va a la impresora
        Livewire::test(PantallaCasilleros::class)
            ->mountAction('cambiarCasillero', ['paquete' => $paquete->id])
            ->setActionData(['casillero' => 'B2', 'reimprimir' => false])
            ->callMountedAction();
        $this->assertSame(1, \App\Models\Impresion::query()->count());
    }

    public function test_cambiar_casillero_no_abre_un_paquete_que_ya_no_espera(): void
    {
        $this->armado();
        $entregado = $this->paquete(['ubicacion' => 'A1', 'estado' => 'entregado']);
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(PantallaCasilleros::class)
            ->mountAction('cambiarCasillero', ['paquete' => $entregado->id])
            ->assertNotified('Ese paquete ya no espera en la oficina');

        $this->assertSame('A1', $entregado->fresh()->ubicacion);
    }

    public function test_la_pantalla_revisa_el_permiso_en_cada_pedido(): void
    {
        // A Ana le cambian el rol con la página abierta: lo que pida después ya no pasa (Filament revisa el acceso en
        // cada pedido, y además cada método revisa su permiso)
        $this->armado();
        $ana = $this->usuario('cajero', ['name' => 'Ana']);
        $this->actingAs($ana);
        $pagina = Livewire::test(PantallaCasilleros::class);

        $ana->syncRoles(['repartidor']);

        $pagina->call('marcarLleno', 'A1')->assertForbidden();
        $this->assertNull(Casillero::query()->where('codigo', 'A1')->value('llena_at'));
    }

    public function test_cambiar_casillero_pide_uno_de_la_lista_y_distinto(): void
    {
        $this->armado();
        $paquete = $this->paquete(['ubicacion' => 'A1']);
        $this->actingAs($this->usuario('cajero'));

        foreach (['A1', 'Z9', Casilleros::AUTOMATICO] as $mal) {
            Livewire::test(PantallaCasilleros::class)
                ->mountAction('cambiarCasillero', ['paquete' => $paquete->id])
                ->setActionData(['casillero' => $mal, 'reimprimir' => false])
                ->callMountedAction()
                ->assertHasActionErrors(['casillero']);
        }

        $this->assertSame('A1', $paquete->fresh()->ubicacion);
    }

    public function test_solo_el_administrador_cambia_los_lugares_de_un_casillero(): void
    {
        $this->armado();

        Livewire::test(PantallaCasilleros::class)
            ->mountAction('verCasillero', ['codigo' => 'A1'])
            ->setActionData(['lugares' => 3, 'activo' => false])
            ->callMountedAction()
            ->assertNotified('A1 guardado');

        $a1 = Casillero::query()->where('codigo', 'A1')->sole();
        $this->assertSame([3, false], [$a1->lugares, $a1->activo]);

        // Caja lo ve, sin el formulario; si arma el pedido a mano, no pasa
        $this->actingAs($this->usuario('cajero'));
        Livewire::test(PantallaCasilleros::class)
            ->mountAction('verCasillero', ['codigo' => 'A2'])
            ->assertDontSee('Lugares de este casillero')
            ->call('callMountedAction')
            ->assertForbidden();
    }

    public function test_el_unico_otro_lugar_no_se_aparta(): void
    {
        // Sin un otro lugar, lo voluminoso sin un casillero vacío no tendría adónde ir
        $this->armado();

        Livewire::test(PantallaCasilleros::class)
            ->mountAction('verCasillero', ['codigo' => 'PISO'])
            ->setActionData(['activo' => false])
            ->callMountedAction()
            ->assertNotified('No se guardó');

        $this->assertTrue((bool) Casillero::query()->where('codigo', 'PISO')->value('activo'));

        // Con otro más, sí. Y la pantalla dice cuál se propone
        Livewire::test(PantallaCasilleros::class)
            ->mountAction('armar')
            ->setActionData(['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO, MESA'])
            ->assertSee('El mueble queda con 6 casilleros, de A1 a B3, más PISO y MESA.')
            ->assertSee('Lo que no entra en ningún casillero va a PISO, el primero; MESA se elige en la lista al registrar.')
            ->callMountedAction()
            ->assertNotified('Mueble guardado');
        Livewire::test(PantallaCasilleros::class)
            ->assertSee('Lo que no entra en ninguno va a PISO; los otros lugares se eligen en la lista al registrar.');

        Livewire::test(PantallaCasilleros::class)
            ->mountAction('verCasillero', ['codigo' => 'PISO'])
            ->setActionData(['activo' => false])
            ->callMountedAction()
            ->assertNotified('PISO guardado');

        $this->assertFalse((bool) Casillero::query()->where('codigo', 'PISO')->value('activo'));
    }

    public function test_los_ajustes_del_reparto(): void
    {
        $this->armado();

        Livewire::test(PantallaCasilleros::class)
            ->mountAction('ajustes')
            ->assertActionDataSet(['encendido' => true, 'lugares' => 5, 'orden_filas' => 'A B', 'columnas_desde' => 'inicio', 'chico_hasta' => 3, 'contenedor_lugares' => 2])
            ->setActionData(['orden_filas' => 'b', 'columnas_desde' => 'fin', 'contenedor_lugares' => 3])
            ->callMountedAction()
            ->assertNotified('Ajustes guardados');

        $config = Casilleros::config();
        $this->assertSame(['B', 'A'], $config['orden_filas']);
        $this->assertSame('fin', $config['columnas_desde']);
        $this->assertSame(3, $config['tarifas'][1]['lugares']);

        // Lo chico no puede costar más que un contenedor
        Livewire::test(PantallaCasilleros::class)
            ->mountAction('ajustes')
            ->setActionData(['chico_hasta' => 6])
            ->callMountedAction()
            ->assertNotified('Lo chico tiene que costar menos que un contenedor');
        $this->assertSame(3.0, Casilleros::config()['tarifas'][0]['hasta']);

        // Ni ocupar más que un contenedor, y un contenedor no ocupa más que un casillero
        foreach ([
            [['chico_lugares' => 3, 'contenedor_lugares' => 2], 'Lo chico no puede ocupar más lugares que un contenedor'],
            [['lugares' => 3, 'contenedor_lugares' => 4], 'Un contenedor no puede ocupar más lugares que un casillero'],
        ] as [$datos, $aviso]) {
            Livewire::test(PantallaCasilleros::class)
                ->mountAction('ajustes')
                ->setActionData($datos)
                ->callMountedAction()
                ->assertNotified($aviso);
        }

        // Los errores, en español
        Livewire::test(PantallaCasilleros::class)
            ->mountAction('ajustes')
            ->setActionData(['chico_lugares' => 0, 'contenedor_hasta' => ''])
            ->callMountedAction()
            ->assertHasActionErrors(['chico_lugares', 'contenedor_hasta'])
            ->assertSee(['Al menos 1 lugar.', 'Escribe hasta qué precio es un contenedor.']);
    }

    public function test_los_textos_del_mueble(): void
    {
        $this->armado();
        $this->paquete(['ubicacion' => 'A1'], ['domicilio' => true, 'domicilio_estado' => 'en_ruta']);
        Casilleros::guardarConfig(['lugares' => 1, 'columnas_desde' => 'fin']);

        Livewire::test(PantallaCasilleros::class)
            // Lo que va en ruta también para el lector de pantalla
            ->assertSeeHtml('aria-label="A1: 1 de 1 lugares, lleno, 1 en ruta"')
            ->assertSee(['Cada casillero tiene 1 lugar.', 'desde la última columna'])
            ->assertDontSee(['1 lugares.', 'la columna la última']);
    }

    public function test_el_buscador_resalta_donde_esta(): void
    {
        $this->armado();
        // Como los de verdad, que empiezan en el #1001
        $paquete = $this->paquete(['ubicacion' => 'B2', 'destinatario_nombre' => 'María Fernández'], ['id' => 1024]);
        $talon = '#1024';

        foreach ([$talon, '1024', 'REF-1024', $paquete->codigo, 'maría', 'b2'] as $buscado) {
            Livewire::test(PantallaCasilleros::class)
                ->set('buscar', $buscado)
                ->assertSee([$talon, 'María F.', '→ B2'])
                ->assertSeeHtml('cs-c--encontrado');
        }

        Livewire::test(PantallaCasilleros::class)
            ->set('buscar', 'nadie')
            ->assertSee('No hay nada esperando con «nadie».')
            ->assertDontSeeHtml('cs-c--encontrado');

        // Lo que ya se entregó no está en ningún casillero: no aparece
        $entregado = $this->paquete(['ubicacion' => 'B3', 'destinatario_nombre' => 'María Rojas', 'estado' => 'entregado']);
        Livewire::test(PantallaCasilleros::class)
            ->set('buscar', 'maría')
            ->assertSee($paquete->codigo)
            ->assertDontSee($entregado->codigo);
    }

    public function test_el_buscador_abre_la_fila_de_lo_encontrado(): void
    {
        // En el celular se ve una fila a la vez: buscar lo que está en B muestra la fila B y la marca con un punto
        $this->armado();
        $this->paquete(['ubicacion' => 'B2', 'destinatario_nombre' => 'Luis Rojas']);

        Livewire::test(PantallaCasilleros::class)
            ->assertSeeHtml("x-data=\"{ fila: 'A' }\"")
            ->assertDontSeeHtml('cs-filas__punto')
            ->set('buscar', 'luis')
            ->assertSeeHtml("x-data=\"{ fila: 'B' }\"")
            ->assertSeeHtml('cs-filas__punto');
    }

    public function test_el_buscador_no_abre_un_casillero_que_no_es_del_mueble(): void
    {
        // Antes decía "→ ESTANTE 2" y, al tocarlo, "Ese casillero ya no está": ahora dice dónde espera y deja pasarlo
        $this->armado();
        $this->paquete(['ubicacion' => 'Estante 2', 'destinatario_nombre' => 'Luis Rojas']);

        Livewire::test(PantallaCasilleros::class)
            ->set('buscar', 'luis')
            ->assertSee(['Luis R.', 'fuera de los casilleros: «Estante 2»', 'Cambiar casillero'])
            ->assertDontSee('ESTANTE 2')
            ->assertDontSeeHtml('cs-c--encontrado');
    }

    public function test_las_etiquetas_en_pdf(): void
    {
        // Antes de armar, las del mueble de fábrica: se pegan primero
        $this->actingAs($this->admin)
            ->get(route('filament.admin.casilleros.etiquetas'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->armado();

        $this->get(route('filament.admin.casilleros.etiquetas'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($this->usuario('repartidor'))
            ->get(route('filament.admin.casilleros.etiquetas'))
            ->assertForbidden();
    }

    // ── Paquetes y Entregar paquete ──────────────────────────────────────────────────────────────

    public function test_cambiar_casillero_en_la_lista_de_paquetes(): void
    {
        $this->armado();
        $paquete = $this->paquete(['ubicacion' => 'A1']);
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(PaquetesEnOficina::class)
            ->assertTableActionVisible('cambiar_casillero', $paquete)
            ->callTableAction('cambiar_casillero', $paquete, ['casillero' => 'B3', 'reimprimir' => false])
            ->assertHasNoTableActionErrors()
            ->assertNotified($paquete->codigo . ' pasó a B3');

        $this->assertSame('B3', $paquete->fresh()->ubicacion);

        // Uno ya entregado no tiene casillero que cambiar
        $entregado = $this->paquete(['ubicacion' => 'A2', 'estado' => 'entregado']);
        Livewire::test(ListPackages::class)->assertTableActionHidden('cambiar_casillero', $entregado);
        $this->assertFalse(\App\Support\CambiarCasillero::puede($entregado));

        // Y quien no usa los casilleros, tampoco (aunque llegue a llamarlo)
        $this->actingAs($this->usuario('repartidor'));
        $this->assertFalse(\App\Support\CambiarCasillero::puede($paquete->fresh()));
    }

    public function test_sin_el_mueble_armado_no_hay_cambiar_casillero_ni_filtro(): void
    {
        $paquete = $this->paquete(['ubicacion' => 'A1']);
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(PaquetesEnOficina::class)
            ->assertTableActionHidden('cambiar_casillero', $paquete)
            ->assertTableFilterHidden('casillero');
    }

    public function test_el_filtro_de_casillero_es_exacto(): void
    {
        $this->armado();
        Casilleros::armar(['filas' => 'A B', 'columnas' => 11, 'otros' => 'PISO']);
        $b1 = $this->paquete(['ubicacion' => 'B1']);
        $b10 = $this->paquete(['ubicacion' => 'B10']);
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(ListPackages::class)
            ->filterTable('casillero', 'B1')
            ->assertCanSeeTableRecords([$b1])
            ->assertCanNotSeeTableRecords([$b10]);
    }

    public function test_entregar_dice_el_talon_y_lo_otro_que_espera_del_mismo_destinatario(): void
    {
        $this->armado();
        $paquete = $this->paquete(['ubicacion' => 'A1', 'destinatario_telefono' => '+59170000001']);
        $otro = $this->paquete(['ubicacion' => 'B2', 'destinatario_telefono' => '+59170000001']);
        $enCamino = $this->paquete(['ubicacion' => 'B3', 'destinatario_telefono' => '+59170000001'], ['domicilio' => true, 'domicilio_estado' => 'en_ruta']);
        $this->actingAs($this->usuario('cajero'));

        $pagina = Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->assertSee('Paquete #' . str_pad((string) $paquete->id, 4, '0', STR_PAD_LEFT))
            ->assertSee('También tiene')
            ->assertSee(['#' . str_pad((string) $otro->id, 4, '0', STR_PAD_LEFT), 'en B2'])
            ->assertSee(['#' . str_pad((string) $enCamino->id, 4, '0', STR_PAD_LEFT), 'en camino']);

        // Cada uno se abre tocándolo (el buscador no entiende "#1025"); el que va en camino, no
        $pagina->assertSeeHtml('seleccionar(' . $otro->id . ')')
            ->assertDontSeeHtml('seleccionar(' . $enCamino->id . ')')
            ->assertSee('Toca uno para entregarlo.');

        // Los otros, sin el mismo paquete
        $this->assertSame(
            ['#' . str_pad((string) $otro->id, 4, '0', STR_PAD_LEFT), '#' . str_pad((string) $enCamino->id, 4, '0', STR_PAD_LEFT)],
            array_column($pagina->instance()->otrosDelDestinatario, 'talon'),
        );

        // El repartidor, en la puerta del cliente, no ve lo que espera en la oficina: entrega lo suyo
        $luis = $this->usuario('repartidor');
        $suyo = $this->paquete(['ubicacion' => 'A3', 'destinatario_telefono' => '+59170000001'], [
            'domicilio' => true, 'domicilio_estado' => 'en_ruta', 'domicilio_repartidor_id' => $luis->id,
        ]);
        $this->actingAs($luis);

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $suyo->id)
            ->assertSee($suyo->codigo)
            ->assertDontSee('También tiene');

        // Tocar uno lo abre, como al buscarlo
        $this->actingAs($this->usuario('cajero'));
        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->call('seleccionar', $otro->id)
            ->assertSet('busqueda', $otro->codigo)
            ->assertSee('Paquete #' . str_pad((string) $otro->id, 4, '0', STR_PAD_LEFT));
    }

    public function test_la_tarjeta_del_celular_no_muestra_el_casillero_de_un_abandonado(): void
    {
        $this->armado();
        $abandonado = $this->paquete(['ubicacion' => 'A1', 'estado' => 'abandonado']);
        $guardado = $this->paquete(['ubicacion' => 'A2']);

        $datos = (new \ReflectionMethod(\App\Filament\Resources\PackageResource::class, 'datosDeTarjeta'))->getClosure();

        $this->assertNull($datos($abandonado, VistaPaquetes::TODOS)['casillero']);
        $this->assertSame('A2', $datos($guardado, VistaPaquetes::TODOS)['casillero']);

        // Lo que va en ruta tampoco está en su casillero (su lugar lo espera, pero el paquete no está ahí)
        $enRuta = $this->paquete(['ubicacion' => 'A3'], ['domicilio' => true, 'domicilio_estado' => 'en_ruta']);
        $this->assertNull($datos($enRuta, VistaPaquetes::TODOS)['casillero']);
    }
}
