<?php

namespace Tests\Feature;

use App\Filament\Pages\RecojoGrande as Pagina;
use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Jobs\EnviarAvisoWhatsapp;
use App\Jobs\EnviarComprobanteRemitente;
use App\Models\Impresion;
use App\Models\Package;
use App\Models\RecojoGrande;
use App\Models\Vendedor;
use App\Services\RecojosGrandes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Recojo grande (5 de diciembre, a pedido de Franz): muchos paquetes de un remitente, por tandas, en un mismo recibo.
 * Cada tanda: sus talones y los avisos de sus destinatarios. Al terminar: el comprobante con todos.
 */
class RecojoGrandeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // En espera, como en el hosting: así se ve qué se mandó a la impresora
        config([
            'encarbox.impresion' => 'cola',
            'encarbox.imprimir_al_registrar' => true,
            'encarbox.whatsapp_api_enabled' => true,
            'encarbox.whatsapp_comprobante_remitente' => true,
            'encarbox.whatsapp_enabled' => false,
        ]);
    }

    private function recojo(int $anunciados = 100): RecojoGrande
    {
        return RecojosGrandes::abrir('Stiven Store', '70001234', $anunciados, auth()->user());
    }

    /** Registra una tanda de $cuantos paquetes, como desde los botones de la pantalla. */
    private function tanda(RecojoGrande $recojo, int $cuantos, array $cambios = []): mixed
    {
        $pagina = Livewire::withQueryParams(['recojo' => $recojo->id, 'tanda' => $cuantos])->test(CreatePackage::class);
        $claves = array_keys($pagina->get('data.paquetes'));
        $this->assertCount($cuantos, $claves);

        static $n = 0;

        foreach ($claves as $clave) {
            $n++;
            $pagina->set("data.paquetes.{$clave}.destinatario_nombre", "Cliente {$n}")
                ->set("data.paquetes.{$clave}.destinatario_telefono", '7' . str_pad((string) $n, 7, '0', STR_PAD_LEFT))
                ->set("data.paquetes.{$clave}.descripcion", 'Caja')
                ->set("data.paquetes.{$clave}.costo_almacenaje", 3)
                ->set("data.paquetes.{$clave}.ubicacion", 'B4');
        }

        foreach ($cambios as $campo => $valor) {
            $pagina->set($campo, $valor);
        }

        return $pagina->call('create');
    }

    public function test_las_tandas_van_al_mismo_recibo_con_sus_talones_y_avisos_y_el_comprobante_al_terminar(): void
    {
        Queue::fake();
        $this->actingAs($this->usuario('cajero'));
        $recojo = $this->recojo();

        $this->tanda($recojo, 5)->assertHasNoFormErrors()->assertRedirect(Pagina::getUrl());
        $recojo->refresh();
        $this->assertNotNull($recojo->lote);
        $this->assertSame('5 de 100', RecojosGrandes::cuenta($recojo));

        // La tanda: solo sus talones, sin el recibo del remitente
        $this->assertSame(1, Impresion::count());
        $this->assertStringStartsWith('5 talones de ', Impresion::sole()->descripcion);
        Queue::assertPushed(EnviarAvisoWhatsapp::class, 5);
        Queue::assertNotPushed(EnviarComprobanteRemitente::class);
        $this->assertSame(0, Vendedor::count());

        $this->tanda($recojo, 1)->assertHasNoFormErrors();
        $this->assertSame(6, Package::where('lote', $recojo->lote)->count());
        $this->assertSame(6, Package::count());
        // Solo el aviso del nuevo: los de antes no se repiten
        Queue::assertPushed(EnviarAvisoWhatsapp::class, 6);
        $this->assertStringStartsWith('1 talón de ', Impresion::latest('id')->first()->descripcion);

        $this->assertTrue(RecojosGrandes::terminar($recojo, auth()->user(), imprimir: true, porWhatsapp: true));
        $this->assertSame('terminado', $recojo->fresh()->estado);
        $this->assertSame("Recibo {$recojo->lote}", Impresion::latest('id')->first()->descripcion);
        Queue::assertPushed(EnviarComprobanteRemitente::class, 1);
        $this->assertSame(1, Vendedor::count());

        // Dos veces no: el comprobante sale una sola
        $this->assertFalse(RecojosGrandes::terminar($recojo->fresh(), auth()->user(), true, true));
        Queue::assertPushed(EnviarComprobanteRemitente::class, 1);
    }

    public function test_el_remitente_es_el_del_recojo_aunque_la_pagina_mande_otro(): void
    {
        Queue::fake();
        $this->actingAs($this->usuario('cajero'));
        $recojo = $this->recojo();

        $this->tanda($recojo, 1, ['data.remitente_nombre' => 'Otra Persona', 'data.remitente_telefono' => '79999999'])
            ->assertHasNoFormErrors();

        $p = Package::sole();
        $this->assertSame('Stiven Store', $p->remitente_nombre);
        $this->assertSame('+59170001234', $p->remitente_telefono);
    }

    public function test_un_recojo_terminado_no_recibe_mas_tandas(): void
    {
        Queue::fake();
        $this->actingAs($this->usuario('cajero'));
        $recojo = $this->recojo();

        $pagina = Livewire::withQueryParams(['recojo' => $recojo->id, 'tanda' => 1])->test(CreatePackage::class);
        $this->tanda($recojo, 1);
        RecojosGrandes::terminar($recojo->fresh(), auth()->user(), false, false);

        $clave = array_key_first($pagina->get('data.paquetes'));
        $pagina->set("data.paquetes.{$clave}.destinatario_nombre", 'Tarde')
            ->set("data.paquetes.{$clave}.destinatario_telefono", '71112222')
            ->set("data.paquetes.{$clave}.descripcion", 'Caja')
            ->set("data.paquetes.{$clave}.costo_almacenaje", 3)
            ->set("data.paquetes.{$clave}.ubicacion", 'B4')
            ->call('create')
            ->assertHasFormErrors(['remitente_nombre']);

        $this->assertSame(1, Package::count());
    }

    public function test_cancelar_solo_sin_paquetes_y_terminar_solo_con(): void
    {
        Queue::fake();
        $this->actingAs($this->usuario('cajero'));

        $vacio = $this->recojo();
        try {
            RecojosGrandes::terminar($vacio, auth()->user(), true, false);
            $this->fail('Terminó un recojo sin paquetes');
        } catch (InvalidArgumentException) {
        }
        RecojosGrandes::cancelar($vacio);
        $this->assertSame('cancelado', $vacio->estado);

        $conPaquetes = $this->recojo();
        $this->tanda($conPaquetes, 1);
        $this->expectException(InvalidArgumentException::class);
        RecojosGrandes::cancelar($conPaquetes->fresh());
    }

    public function test_la_pantalla_anota_el_recojo_y_ofrece_las_tandas(): void
    {
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(Pagina::class)
            ->assertSee('No hay recojos grandes abiertos')
            ->callAction('nuevo', ['nombre' => 'Stiven Store', 'telefono' => '70001234', 'anunciados' => 100])
            ->assertHasNoActionErrors()
            ->assertSee('Stiven Store')
            ->assertSee('Registrar una tanda de')
            ->assertSee('tanda=10', false);

        $this->assertSame(100, RecojoGrande::sole()->anunciados);
    }

    public function test_el_repartidor_no_entra(): void
    {
        $this->actingAs($this->usuario('repartidor'));

        $this->get(Pagina::getUrl())->assertForbidden();
    }
}
