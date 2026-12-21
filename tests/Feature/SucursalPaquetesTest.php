<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Http\Middleware\PanelPorSucursal;
use App\Models\Package;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Vendedor;
use App\Services\Sucursales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Los paquetes de cada sucursal (V4, parte 4b, 21 de diciembre; Franz eligió 1A, 2A, 3A y 4A): en el panel cada
 * oficina ve y entrega solo lo suyo, revisado en el servidor (el filtro del modelo Package); el administrador general
 * elige qué mirar con el selector de arriba; el repartidor lleva de cualquier sucursal. Fuera del panel (el seguimiento,
 * la página del vendedor, WhatsApp) no se filtra.
 */
class SucursalPaquetesTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $cochabamba;

    private Sucursal $quillacollo;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 10:00:00');
        config(['encarbox.impresion' => 'cola', 'encarbox.imprimir_al_registrar' => false]);

        $this->cochabamba = Sucursal::query()->where('principal', true)->sole();
        $this->quillacollo = Sucursal::query()->where('nombre', 'Quillacollo')->sole();
        // Quillacollo atendiendo: recién con dos activas aparecen el selector y el campo del registro
        $this->quillacollo->forceFill(['activa' => true])->save();
        Sucursales::olvidarFiltro();
    }

    protected function tearDown(): void
    {
        Sucursales::enPanel(false);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function de(Sucursal $sucursal, string $nombre, array $columnas = []): Package
    {
        return $this->paquete(['destinatario_nombre' => $nombre], ['sucursal_id' => $sucursal->getKey()] + $columnas);
    }

    private function cuenta(string $rol, ?Sucursal $sucursal, array $datos = []): User
    {
        return $this->usuario($rol, $datos + ['sucursal_id' => $sucursal?->getKey()]);
    }

    public function test_un_paquete_nuevo_queda_en_la_sucursal_de_quien_lo_registra(): void
    {
        // Sin nadie en el panel (WhatsApp, la tienda, la consola): la principal
        $this->assertSame($this->cochabamba->getKey(), $this->paquete()->sucursal_id);

        // Quien registra en el panel: la suya
        $this->actingAs($this->cuenta('cajero', $this->quillacollo));
        Sucursales::enPanel(true);
        $this->assertSame($this->quillacollo->getKey(), $this->paquete()->sucursal_id);

        // Desde Quillacollo, uno de Cochabamba no se ve; por eso el código nuevo se busca entre todas (generarCodigo
        // salta el filtro) y nunca repite uno de otra oficina
        $deCochabamba = $this->de($this->cochabamba, 'Ana Rojas');
        $this->assertFalse(Package::query()->where('codigo', $deCochabamba->codigo)->exists());
        $this->assertTrue(Package::withoutGlobalScope(Package::FILTRO_SUCURSAL)->where('codigo', $deCochabamba->codigo)->exists());
    }

    public function test_caja_de_quillacollo_ve_solo_sus_paquetes_en_el_panel(): void
    {
        $deCochabamba = $this->de($this->cochabamba, 'Ana Rojas');
        $deQuillacollo = $this->de($this->quillacollo, 'Luis Vargas');
        $this->actingAs($this->cuenta('cajero', $this->quillacollo));

        $this->get('/admin/packages')
            ->assertOk()
            ->assertSee($deQuillacollo->codigo)
            ->assertDontSee($deCochabamba->codigo);

        // Arriba, el nombre de su sucursal (no el selector)
        $this->get('/admin')->assertOk()->assertSee('Quillacollo')->assertDontSee('eb-sucursal-vista');

        // Y por cualquier camino del panel: un paquete de otra oficina no existe
        Sucursales::enPanel(true);
        $this->assertNull(Package::find($deCochabamba->getKey()));
        $this->assertSame([$deQuillacollo->getKey()], Package::query()->pluck('id')->all());
    }

    public function test_entregar_dice_de_que_sucursal_es_un_paquete_ajeno_sin_mostrarlo(): void
    {
        $deCochabamba = $this->de($this->cochabamba, 'Ana Rojas');
        $deQuillacollo = $this->de($this->quillacollo, 'Luis Vargas');
        $this->actingAs($this->cuenta('cajero', $this->quillacollo));
        Sucursales::enPanel(true);

        Livewire::test(EntregaPaquete::class)
            ->set('busqueda', $deCochabamba->codigo)
            ->call('buscar')
            ->assertNotified('Este paquete es de la sucursal Cochabamba: se entrega allá.')
            ->assertSet('paquete', null)
            ->assertDontSee('Ana Rojas');

        // Por el talón, lo mismo; abrirlo por su número tampoco lo trae
        Livewire::test(EntregaPaquete::class)
            ->set('busqueda', 'REF-' . str_pad((string) $deCochabamba->getKey(), 4, '0', STR_PAD_LEFT))
            ->call('buscar')
            ->assertNotified('Este paquete es de la sucursal Cochabamba: se entrega allá.')
            ->call('seleccionar', $deCochabamba->getKey())
            ->assertSet('paquete', null);

        // Lo suyo, sí; y lo que no existe, como siempre
        Livewire::test(EntregaPaquete::class)
            ->set('busqueda', $deQuillacollo->codigo)
            ->call('buscar')
            ->assertSee('Luis Vargas');
        Livewire::test(EntregaPaquete::class)
            ->set('busqueda', 'ENB-ZZZZZZ')
            ->call('buscar')
            ->assertNotified('No se encontró ningún paquete con ese código');
    }

    public function test_el_general_elige_que_sucursal_mirar_con_el_selector(): void
    {
        $deCochabamba = $this->de($this->cochabamba, 'Ana Rojas');
        $deQuillacollo = $this->de($this->quillacollo, 'Luis Vargas');
        $general = $this->usuario('admin');
        $this->actingAs($general);

        // Al empezar, «Todas»: ve todo, con el selector arriba
        $this->get('/admin/packages')->assertOk()->assertSee([$deCochabamba->codigo, $deQuillacollo->codigo, 'eb-sucursal-vista']);

        $this->post('/admin/sucursal/vista', ['sucursal' => (string) $this->quillacollo->getKey()])->assertRedirect();
        $this->assertSame($this->quillacollo->getKey(), $general->fresh()->sucursal_vista_id);
        $this->get('/admin/packages')->assertOk()->assertSee($deQuillacollo->codigo)->assertDontSee($deCochabamba->codigo);

        $this->post('/admin/sucursal/vista', ['sucursal' => 'todas'])->assertRedirect();
        $this->assertNull($general->fresh()->sucursal_vista_id);
        $this->get('/admin/packages')->assertOk()->assertSee([$deCochabamba->codigo, $deQuillacollo->codigo]);

        // Una que no está activa, o cualquier otra cosa: no
        $this->quillacollo->forceFill(['activa' => false])->save();
        $this->post('/admin/sucursal/vista', ['sucursal' => (string) $this->quillacollo->getKey()])->assertStatus(422);
        $this->post('/admin/sucursal/vista', ['sucursal' => 'cualquiera'])->assertStatus(422);
        // Con una sola activa, el selector no aparece
        $this->get('/admin/packages')->assertOk()->assertDontSee('eb-sucursal-vista');
    }

    public function test_solo_el_general_usa_el_selector(): void
    {
        foreach ([$this->cuenta('cajero', $this->cochabamba), $this->cuenta('admin', $this->quillacollo), $this->cuenta('repartidor', $this->cochabamba)] as $cuenta) {
            $this->actingAs($cuenta)->post('/admin/sucursal/vista', ['sucursal' => 'todas'])->assertForbidden();
            $this->assertNull($cuenta->fresh()->sucursal_vista_id);
        }
    }

    public function test_el_repartidor_lleva_de_cualquier_sucursal(): void
    {
        $repartidor = $this->cuenta('repartidor', $this->quillacollo);
        $suyo = $this->de($this->cochabamba, 'Ana Rojas', [
            'domicilio' => true, 'domicilio_estado' => 'programado', 'domicilio_pagado_at' => now(), 'domicilio_monto' => 15,
            'domicilio_fecha' => now()->toDateString(), 'domicilio_repartidor_id' => $repartidor->getKey(), 'domicilio_repartidor' => $repartidor->name,
        ]);
        $this->actingAs($repartidor);
        Sucursales::enPanel(true);

        $this->assertNull(Sucursales::filtro());
        // En Entregar encuentra el suyo, aunque sea de Cochabamba (ya ve solo lo que le asignan)
        Livewire::test(EntregaPaquete::class)
            ->set('busqueda', $suyo->codigo)
            ->call('buscar')
            ->assertSee('Ana Rojas');
    }

    public function test_al_registrar_cada_uno_en_la_suya_y_el_general_elige(): void
    {
        $datos = fn (array $mas = []): array => $mas + [
            'remitente_nombre' => 'Tienda Sol',
            'remitente_telefono' => '70000099',
        ];
        $paquete = [
            'destinatario_nombre' => 'María Fernández',
            'destinatario_telefono' => '70000001',
            'descripcion' => 'Caja',
            'bultos' => 1,
            'costo_almacenaje' => 3,
            'estado_recepcion' => 'buen_estado',
            'ubicacion' => 'B4',
        ];
        Sucursales::enPanel(true);

        // Caja de Quillacollo: sin preguntar, en la suya
        $this->actingAs($this->cuenta('cajero', $this->quillacollo));
        $pagina = Livewire::test(CreatePackage::class)->assertFormFieldIsHidden('sucursal_id');
        $pagina->fillForm($datos() + ['paquetes' => [array_key_first($pagina->get('data.paquetes')) => $paquete]])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame($this->quillacollo->getKey(), Package::query()->latest('id')->first()->sucursal_id);

        // El general mirando «Todas»: tiene que elegir
        $this->actingAs($this->usuario('admin'));
        Sucursales::olvidarFiltro();
        $pagina = Livewire::test(CreatePackage::class)->assertFormFieldIsVisible('sucursal_id');
        $clave = array_key_first($pagina->get('data.paquetes'));
        $pagina->fillForm($datos(['sucursal_id' => null]) + ['paquetes' => [$clave => $paquete]])
            ->call('create')
            ->assertHasFormErrors(['sucursal_id' => 'required']);
        $pagina->fillForm($datos(['sucursal_id' => $this->quillacollo->getKey()]) + ['paquetes' => [$clave => ['destinatario_nombre' => 'Juan Rojas', 'destinatario_telefono' => '70000002'] + $paquete]])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame($this->quillacollo->getKey(), Package::withoutGlobalScope(Package::FILTRO_SUCURSAL)->where('destinatario_nombre', 'Juan Rojas')->sole()->sucursal_id);
    }

    public function test_fuera_del_panel_no_se_filtra(): void
    {
        $deCochabamba = $this->de($this->cochabamba, 'Ana Rojas');
        $deQuillacollo = $this->de($this->quillacollo, 'Luis Vargas');
        $vendedor = Vendedor::anotar('70000099', 'Tienda de prueba');

        // Alguien de Quillacollo con la sesión abierta mira la página de un vendedor: ve los de las dos oficinas
        $this->actingAs($this->cuenta('cajero', $this->quillacollo))
            ->get('/v/' . $vendedor->enlace)
            ->assertOk()
            ->assertSee([$deCochabamba->codigo, $deQuillacollo->codigo]);

        // Y el filtro va también en los pedidos de Livewire de las pantallas del panel
        $this->assertContains(PanelPorSucursal::class, \Livewire\Livewire::getPersistentMiddleware());
    }

    public function test_las_incidencias_y_sus_fotos_son_de_cada_sucursal(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $caja = $this->cuenta('cajero', $this->quillacollo);
        $foto = fn () => [\Illuminate\Http\UploadedFile::fake()->image('caja.jpg', 400, 300)];
        $deCochabamba = \App\Services\Incidencias::anotar($this->de($this->cochabamba, 'Ana Rojas'), 'danado', 'destinatario', 'La caja llegó mojada', $foto(), $caja);
        $deQuillacollo = \App\Services\Incidencias::anotar($this->de($this->quillacollo, 'Luis Vargas'), 'danado', 'destinatario', 'La caja llegó abierta', $foto(), $caja);
        $url = fn ($incidencia) => route('filament.admin.incidencia.foto', ['incidencia' => $incidencia->id, 'foto' => 1]);

        $this->actingAs($caja);
        $this->get($url($deQuillacollo))->assertOk();
        $this->get($url($deCochabamba))->assertNotFound();
        $this->get('/admin/incidencias')->assertOk()->assertSee('La caja llegó abierta')->assertDontSee('La caja llegó mojada');

        // El general, en «Todas», ve las dos
        $this->actingAs($this->usuario('admin'))->get($url($deCochabamba))->assertOk();
    }
}
