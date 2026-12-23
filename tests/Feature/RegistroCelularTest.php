<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource;
use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Models\Package;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Registrar en el celular, más corto (23 de diciembre, a pedido de Franz, 1A). Lo que se ve o se esconde lo hace la página
 * (public/css/registro.css); aquí, las marcas que necesita, y que un paquete sin llenar siga contando como vacío aunque
 * traiga «Varios» puesto.
 */
class RegistroCelularTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_pagina_lleva_lo_que_el_celular_necesita(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $html = Livewire::test(CreatePackage::class)->html();

        foreach (['eb-r-remitente', 'eb-r-paquetes', 'eb-r-resumen__fila', 'eb-r-opcion', 'eb-r-mas', 'eb-toque', 'Más opciones', 'Otro…', 'x-bind:data-corto', 'Registrar y otro recibo'] as $marca) {
            $this->assertStringContainsString($marca, $html);
        }

        // Filament pasa los atributos por dos componentes: escapados dos veces, Alpine no los entendería
        $this->assertStringNotContainsString('&amp;#039;', $html);
        $this->assertStringContainsString("JSON.parse('[2,3,5,7]')", $html);
        // Los textos de siempre siguen, para la computadora
        $this->assertStringContainsString('Más datos: bultos, cómo llegó, frágil, valores, carnet y observaciones', $html);
    }

    public function test_el_titulo_corto(): void
    {
        $this->assertSame('3 · María Fernández · B4 · Bs 5', PackageResource::tituloCorto('Paquete 3 de 35 · María Fernández · B4', ['costo_almacenaje' => '5']));
        $this->assertSame('Paquete · A1 · Bs 3', PackageResource::tituloCorto('Paquete · A1', ['costo_almacenaje' => 3]));
        $this->assertSame('2 · Ana → Oruro', PackageResource::tituloCorto('Paquete 2 de 3 · Ana → Oruro', ['costo_almacenaje' => 3, 'se_envia' => true]));
        $this->assertSame('Paquete', PackageResource::tituloCorto('Paquete', ['costo_almacenaje' => '']));
    }

    public function test_un_paquete_con_solo_varios_sigue_vacio(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $pagina = Livewire::test(CreatePackage::class);
        $clave = array_key_first($pagina->get('data.paquetes'));
        $conAlgo = fn (): array => (new \ReflectionMethod(CreatePackage::class, 'paquetesConAlgo'))->invoke($pagina->instance());

        $pagina->set("data.paquetes.{$clave}.descripcion", 'Varios');
        $this->assertSame([], $conAlgo());

        $pagina->set("data.paquetes.{$clave}.descripcion", 'Zapatos');
        $this->assertCount(1, $conAlgo());
    }

    public function test_en_editar_no_hay_nada_de_un_toque_del_celular(): void
    {
        $this->actingAs($this->usuario('admin'));

        $html = Livewire::test(PackageResource\Pages\EditPackage::class, ['record' => $this->paquete()->getKey()])->html();
        $this->assertStringNotContainsString('eb-toque', $html);
        $this->assertStringNotContainsString('Otro…', $html);
        $this->assertStringContainsString('data-tarifa="3"', $html);
        $this->assertSame(1, Package::query()->count());
    }
}
