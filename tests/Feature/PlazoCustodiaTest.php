<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource\Pages\PaquetesEnOficina;
use App\Filament\Resources\VendedorResource;
use App\Filament\Resources\VendedorResource\Pages\ListVendedores;
use App\Models\Bitacora;
use App\Models\Package;
use App\Models\User;
use App\Models\Vendedor;
use App\Services\EnlaceVendedor;
use App\Services\PlazoCustodia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El plazo de custodia (27 de noviembre, a pedido de Franz): a los 30 días, un mensaje al vendedor con todos sus paquetes
 * que nadie recogió, desde el WhatsApp de la oficina; 15 días después, el administrador los puede dar por abandonados.
 */
class PlazoCustodiaTest extends TestCase
{
    use RefreshDatabase;

    private User $caja;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 09:00:00');
        $this->caja = $this->usuario('cajero', ['name' => 'Caja de prueba']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un paquete de "Retiro en oficina" de ese remitente, registrado ese día. */
    private function deTienda(string $registrado, array $datos = [], array $columnas = []): Package
    {
        return $this->paquete($datos + ['remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '70000099'],
            ['created_at' => Carbon::parse($registrado)] + $columnas);
    }

    public function test_cumple_el_plazo_a_los_30_dias_del_calendario(): void
    {
        $cumplio = $this->deTienda('2026-10-27 18:00:00');
        $falta = $this->deTienda('2026-10-28 08:00:00');
        $domicilio = $this->deTienda('2026-10-01 10:00:00', columnas: ['domicilio' => true, 'domicilio_estado' => 'programado']);

        $this->assertTrue(PlazoCustodia::cumplio($cumplio));
        $this->assertFalse(PlazoCustodia::cumplio($falta));
        // Un domicilio en marcha lo atiende el mapa: no es de este aviso
        $this->assertFalse(PlazoCustodia::cumplio($domicilio));
        $this->assertSame([$cumplio->id], PlazoCustodia::porAvisar(Package::query())->pluck('id')->all());
    }

    public function test_el_mensaje_lleva_todos_sus_paquetes_y_su_enlace(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->deTienda('2026-10-20 10:00:00', ['codigo' => 'ENB-AAAA11', 'destinatario_nombre' => 'María Fernández Rojas']);
        $this->deTienda('2026-10-25 10:00:00', ['codigo' => 'ENB-BBBB22', 'destinatario_nombre' => 'Juan Pérez']);
        // De otro remitente: no va
        $this->paquete(['codigo' => 'ENB-CCCC33', 'remitente_telefono' => '70000055'], ['created_at' => Carbon::parse('2026-10-20')]);

        $lista = PlazoCustodia::delRemitente('+591 7000 0099');
        $mensaje = PlazoCustodia::mensaje($lista, $vendedor);

        $this->assertSame(['ENB-AAAA11', 'ENB-BBBB22'], $lista->pluck('codigo')->all());
        $this->assertStringStartsWith('Hola, Tienda Sol. Le escribimos de Encarbox. Estos paquetes que nos dejó cumplieron 30 días', $mensaje);
        $this->assertStringContainsString("• María Fernández · ENB-AAAA11 · desde el 20 de octubre\n• Juan Pérez · ENB-BBBB22 · desde el 25 de octubre", $mensaje);
        $this->assertStringContainsString('si en los próximos 15 días nadie los retira, se consideran abandonados', $mensaje);
        $this->assertStringContainsString($vendedor->url(), $mensaje);
        $this->assertStringNotContainsString('ENB-CCCC33', $mensaje);

        // Con uno solo, en singular
        $uno = PlazoCustodia::mensaje($lista->take(1));
        $this->assertStringContainsString('Este paquete que nos dejó cumplió 30 días', $uno);
        $this->assertStringContainsString('nadie lo retira, se considera abandonado', $uno);
    }

    public function test_avisar_al_remitente_desde_paquetes_anota_todos_los_suyos(): void
    {
        $this->actingAs($this->caja);
        $uno = $this->deTienda('2026-10-20 10:00:00', ['destinatario_nombre' => 'María']);
        $dos = $this->deTienda('2026-10-25 10:00:00');
        $nuevo = $this->deTienda('2026-11-20 10:00:00');

        $pagina = Livewire::test(PaquetesEnOficina::class)
            ->assertTableActionVisible('avisar_plazo', $uno)
            ->assertTableActionHidden('avisar_plazo', $nuevo)
            ->mountTableAction('avisar_plazo', $uno)
            ->assertSee('Para Tienda Sol, al 70000099. Sus paquetes cumplieron 30 días en la oficina.')
            ->assertSee($dos->codigo);

        $botones = $pagina->instance()->getMountedTableAction()->getVisibleModalFooterActions();
        $this->assertSame(['whatsapp', 'submit', 'cancel'], array_keys($botones));
        $this->assertStringStartsWith('https://wa.me/59170000099?text=', $botones['whatsapp']->getUrl());

        $pagina->callMountedTableAction()->assertNotified('Anotado: le avisaste de 2 paquetes');

        $this->assertEquals(now(), $uno->fresh()->aviso_vendedor_at);
        $this->assertSame($this->caja->id, $dos->fresh()->aviso_vendedor_por);
        $this->assertNull($nuevo->fresh()->aviso_vendedor_at);

        // Ya no se ofrece, y la lista dice cuándo se le avisó y hasta cuándo
        Livewire::test(PaquetesEnOficina::class)
            ->assertTableActionHidden('avisar_plazo', $uno->fresh())
            ->assertSee('Se le avisó al remitente el 26 de noviembre')
            ->assertSee('Se puede dar por abandonado desde el 11 de diciembre');
    }

    public function test_solo_anota_los_que_mostraba_la_ventana(): void
    {
        $this->actingAs($this->caja);
        $uno = $this->deTienda('2026-10-20 10:00:00');

        $pagina = Livewire::test(PaquetesEnOficina::class)->mountTableAction('avisar_plazo', $uno);

        // Con la ventana abierta, a medianoche otro cumple el plazo: no se anota sin que el vendedor lo haya leído
        $otro = $this->deTienda('2026-10-28 10:00:00');
        Carbon::setTestNow('2026-11-27 00:05:00');

        $pagina->callMountedTableAction()->assertNotified('Anotado: le avisaste de 1 paquete');
        $this->assertNotNull($uno->fresh()->aviso_vendedor_at);
        $this->assertNull($otro->fresh()->aviso_vendedor_at);
    }

    public function test_en_vendedores_dice_cuantos_y_avisa_igual(): void
    {
        $this->actingAs($this->caja);
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->deTienda('2026-10-20 10:00:00');
        $this->deTienda('2026-10-21 10:00:00');

        $this->assertSame('1', VendedorResource::getNavigationBadge());

        Livewire::test(ListVendedores::class)
            ->assertSee('2 paquetes cumplieron 30 días')
            ->assertTableActionVisible('avisar_plazo', $vendedor)
            ->callTableAction('avisar_plazo', $vendedor)
            ->assertNotified('Anotado: le avisaste de 2 paquetes');

        $this->assertNull(VendedorResource::getNavigationBadge());
        $this->assertSame(0, PlazoCustodia::porAvisar(Package::query())->count());
    }

    public function test_dar_por_abandonado_recien_15_dias_despues_del_aviso_y_solo_el_administrador(): void
    {
        $admin = $this->usuario('admin', ['name' => 'Franz']);
        $paquete = $this->deTienda('2026-10-20 10:00:00', ['codigo' => 'ENB-AAAA11'], ['aviso_vendedor_at' => Carbon::parse('2026-11-26 09:00'), 'aviso_vendedor_por' => $this->caja->id]);

        $this->actingAs($admin);
        Livewire::test(PaquetesEnOficina::class)->assertTableActionHidden('dar_por_abandonado', $paquete);
        $this->assertFalse(PlazoCustodia::darPorAbandonado($paquete, $admin));

        Carbon::setTestNow('2026-12-11 08:00:00');
        $paquete->refresh();
        $this->assertTrue(PlazoCustodia::puedeAbandonarse($paquete));

        // Caja no lo ve
        $this->actingAs($this->caja);
        Livewire::test(PaquetesEnOficina::class)->assertTableActionHidden('dar_por_abandonado', $paquete);

        $this->actingAs($admin);
        Livewire::test(PaquetesEnOficina::class)
            ->assertTableActionVisible('dar_por_abandonado', $paquete)
            ->callTableAction('dar_por_abandonado', $paquete)
            ->assertNotified('Paquete dado por abandonado');

        $paquete->refresh();
        $this->assertSame('abandonado', $paquete->estado);
        $this->assertSame($admin->id, $paquete->abandonado_por);
        $nota = Bitacora::query()->where('area', 'paquetes')->latest('id')->first();
        $this->assertSame('Dio por abandonado el paquete ENB-AAAA11', $nota->descripcion);

        // Dos veces no
        $this->assertFalse(PlazoCustodia::darPorAbandonado($paquete, $admin));
    }

    public function test_la_pagina_del_vendedor_muestra_los_viejos_que_esperan_y_hasta_cuando(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $avisado = $this->deTienda('2026-10-01 10:00:00', ['codigo' => 'ENB-AAAA11'], ['aviso_vendedor_at' => Carbon::parse('2026-11-26 09:00')]);
        $entregadoViejo = $this->deTienda('2026-10-01 10:00:00', ['codigo' => 'ENB-BBBB22'], ['estado' => 'entregado']);

        $codigos = EnlaceVendedor::paquetes($vendedor)->pluck('codigo')->all();
        $this->assertContains('ENB-AAAA11', $codigos);
        // Lo entregado de hace más de 30 días ya no
        $this->assertNotContains('ENB-BBBB22', $codigos);

        $this->assertSame(['Cumplió el plazo de custodia', 'Lleva 56 días. Si nadie lo recoge hasta el 10 de diciembre, se considera abandonado.', 'aviso'],
            EnlaceVendedor::estado($avisado));

        $this->get($vendedor->url())->assertOk()->assertSee('ENB-AAAA11')->assertSee('hasta el 10 de diciembre');
    }
}
