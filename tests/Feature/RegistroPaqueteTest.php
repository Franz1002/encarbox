<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Filament\Resources\PackageResource\Pages\EditPackage;
use App\Filament\Resources\PackageResource\Pages\ListPackages;
use App\Models\Package;
use App\Services\WhatsApp\AvisosWhatsapp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * El formulario de registro (20 de noviembre, a pedido de Franz): sin el interruptor de domicilio, que estaba en vano
 * (el domicilio lo pide el destinatario por WhatsApp), y con las mayúsculas del nombre y de la descripción corregidas
 * solas (App\Support\Mayusculas).
 *
 * Y desde el 25 de noviembre, más fácil con muchos paquetes: cada uno numerado («Paquete 3 de 35»), la cuenta arriba,
 * lo que casi no se usa en «Más datos», la tarifa del anterior al agregar otro; y el aviso de WhatsApp se puede enviar
 * otra vez, sobre todo después de corregir el celular en Editar.
 */
class RegistroPaqueteTest extends TestCase
{
    use RefreshDatabase;

    private function paqueteDelFormulario(string $nombre, string $celular, array $mas = []): array
    {
        return $mas + [
            'destinatario_nombre' => $nombre,
            'destinatario_telefono' => $celular,
            'descripcion' => 'Caja',
            'bultos' => 1,
            'costo_almacenaje' => 3,
            'estado_recepcion' => 'buen_estado',
            // Sin el mueble armado, el casillero se escribe a mano
            'ubicacion' => 'B4',
        ];
    }

    /**
     * El formulario con estos paquetes: el primero va en el que trae vacío, los demás con "Agregar otro paquete".
     *
     * @return array{0: Testable, 1: array<int, string>}
     */
    private function formulario(array $paquetes, array $remitente = []): array
    {
        $pagina = Livewire::test(CreatePackage::class);
        $claves = [array_key_first($pagina->get('data.paquetes'))];

        for ($i = 1; $i < count($paquetes); $i++) {
            $pagina->call('mountFormComponentAction', 'data.paquetes', 'add')->call('callMountedFormComponentAction');
            $claves = array_keys($pagina->get('data.paquetes'));
        }

        $datos = $remitente + ['remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '70000099', 'paquetes' => []];

        foreach (array_values($paquetes) as $i => $paquete) {
            $datos['paquetes'][$claves[$i]] = $paquete + ['ubicacion' => $pagina->get("data.paquetes.{$claves[$i]}.ubicacion")];
        }

        return [$pagina->fillForm($datos), $claves];
    }

    public function test_el_registro_no_pregunta_por_el_domicilio(): void
    {
        $this->actingAs($this->usuario('cajero'));

        [$pagina] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001')]);

        $pagina->assertDontSee('Entrega a domicilio')
            ->assertDontSee('Monto del domicilio')
            ->call('create')
            ->assertHasNoFormErrors();

        // Queda para retirar en la oficina: el domicilio lo pide el destinatario por WhatsApp
        $paquete = Package::sole();
        $this->assertFalse((bool) $paquete->domicilio);
        $this->assertNull($paquete->domicilio_direccion);
        $this->assertNull($paquete->domicilio_monto);
    }

    public function test_editar_tampoco_tiene_el_interruptor_de_domicilio_y_no_lo_toca(): void
    {
        // Desde el 20 de noviembre, a pedido de Franz, tampoco en Editar: el domicilio se atiende desde WhatsApp y el
        // Mapa de domicilios. Guardar otra cosa deja el domicilio en marcha como estaba
        $this->actingAs($this->usuario('admin'));
        $paquete = $this->paquete(['ubicacion' => 'B4'], [
            'domicilio' => true, 'domicilio_estado' => 'programado', 'domicilio_direccion' => 'Calle Sucre 123', 'domicilio_monto' => 15,
        ]);

        Livewire::test(EditPackage::class, ['record' => $paquete->getRouteKey()])
            ->assertDontSee('Entrega a domicilio')
            ->assertDontSee('Monto del domicilio')
            ->fillForm(['costo_almacenaje' => 5])
            ->call('save')
            ->assertHasNoFormErrors();

        $paquete->refresh();
        $this->assertSame(5.0, (float) $paquete->costo_almacenaje);
        $this->assertTrue((bool) $paquete->domicilio);
        $this->assertSame(['programado', 'Calle Sucre 123', 15.0], [$paquete->domicilio_estado, $paquete->domicilio_direccion, (float) $paquete->domicilio_monto]);
    }

    public function test_el_nombre_y_la_descripcion_se_corrigen_solos(): void
    {
        $this->actingAs($this->usuario('cajero'));

        [$pagina, $claves] = $this->formulario([
            $this->paqueteDelFormulario('maría DE LOS ángeles', '70000001', ['descripcion' => 'camisa;libro']),
            $this->paqueteDelFormulario('JUAN PÉREZ', '70000002', ['descripcion' => 'CELULAR SAMSUNG']),
        ]);

        // Al salir del campo ya se ven corregidos, también en el título del paquete
        $pagina->assertSet("data.paquetes.{$claves[0]}.destinatario_nombre", 'María de los Ángeles')
            ->assertSet("data.paquetes.{$claves[0]}.descripcion", 'Camisa; Libro')
            ->assertSet("data.paquetes.{$claves[1]}.destinatario_nombre", 'Juan Pérez')
            ->assertSet("data.paquetes.{$claves[1]}.descripcion", 'Celular samsung')
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(
            [['María de los Ángeles', 'Camisa; Libro'], ['Juan Pérez', 'Celular samsung']],
            Package::query()->orderBy('id')->get()->map(fn (Package $p): array => [$p->destinatario_nombre, $p->descripcion])->all(),
        );
    }

    public function test_en_editar_solo_se_corrige_lo_que_se_toca(): void
    {
        $this->actingAs($this->usuario('admin'));
        $paquete = $this->paquete(['destinatario_nombre' => 'cliente de siempre', 'descripcion' => 'caja chica', 'ubicacion' => 'B4']);

        // Guardar otro dato no cambia el nombre ni la descripción de antes
        Livewire::test(EditPackage::class, ['record' => $paquete->getRouteKey()])
            ->fillForm(['costo_almacenaje' => 5])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['cliente de siempre', 'caja chica'], [$paquete->fresh()->destinatario_nombre, $paquete->fresh()->descripcion]);

        // Lo que se toca, sí
        Livewire::test(EditPackage::class, ['record' => $paquete->getRouteKey()])
            ->fillForm(['destinatario_nombre' => 'ana quispe'])
            ->assertSet('data.destinatario_nombre', 'Ana Quispe')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Ana Quispe', $paquete->fresh()->destinatario_nombre);
    }

    public function test_cada_paquete_va_numerado_y_arriba_esta_la_cuenta(): void
    {
        $this->actingAs($this->usuario('cajero'));

        [$pagina] = $this->formulario([
            $this->paqueteDelFormulario('María Fernández', '70000001', ['fragil' => true]),
            $this->paqueteDelFormulario('Juan Pérez', '70000002', ['bultos' => 3]),
            $this->paqueteDelFormulario('Ana Quispe', '70000003'),
        ]);

        $pagina->assertSee('Paquete 1 de 3 · María Fernández')
            ->assertSee('Frágil')
            ->assertSee('Paquete 2 de 3 · Juan Pérez · 3 bultos')
            ->assertSee('Paquete 3 de 3 · Ana Quispe')
            ->assertSee('3 paquetes · 5 bultos')
            // Lo que casi no se usa va aparte, plegado
            ->assertSee('Más datos')
            ->assertSee('Registrar 3 paquetes')
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(3, Package::query()->count());
        $this->assertSame([true, false, false], Package::query()->orderBy('id')->get()->map(fn (Package $p): bool => (bool) $p->fragil)->all());
    }

    public function test_registrar_y_editar_cargan_lo_que_cuida_lo_escrito(): void
    {
        // public/js/registro.js: la barra, agregar rápido y que no se pierda lo escrito mientras el servidor responde
        // (al salir del nombre, Livewire reemplazaba los datos y borraba lo que se iba escribiendo en el celular)
        $this->actingAs($this->usuario('admin'));
        $paquete = $this->paquete(['ubicacion' => 'B4']);

        $this->get(CreatePackage::getUrl())->assertOk()->assertSee('js/registro.js')->assertSee('css/registro.css');
        $this->get(EditPackage::getUrl(['record' => $paquete]))->assertOk()->assertSee('js/registro.js');
        $this->get(ListPackages::getUrl())->assertOk()->assertDontSee('js/registro.js');
    }

    public function test_agregar_otro_paquete_trae_la_tarifa_del_anterior(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $pagina = Livewire::test(CreatePackage::class);
        $primero = array_key_first($pagina->get('data.paquetes'));

        // Sin ventana, la acción corre al montarla: ahí avisa a la página que pliegue y lleve el cursor al nuevo
        $pagina->set("data.paquetes.{$primero}.costo_almacenaje", 5)
            ->call('mountFormComponentAction', 'data.paquetes', 'add')
            ->assertDispatched('registro-paquete-agregado');

        $claves = array_keys($pagina->get('data.paquetes'));
        $this->assertCount(2, $claves);
        $this->assertEquals(5, $pagina->get("data.paquetes.{$claves[1]}.costo_almacenaje"));
        // Lo demás viene vacío: es otro destinatario
        $this->assertNull($pagina->get("data.paquetes.{$claves[1]}.destinatario_nombre"));
    }

    private function conAvisos(): MockInterface
    {
        config(['encarbox.whatsapp_api_enabled' => true]);

        return $this->mock(AvisosWhatsapp::class);
    }

    public function test_el_aviso_se_puede_enviar_otra_vez_desde_paquetes(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete(['destinatario_telefono' => '70000001']);
        $this->conAvisos()->shouldReceive('enviarAviso')->once()
            ->withArgs(fn (Package $p): bool => $p->is($paquete))
            ->andReturn(['enviado' => true, 'motivo' => null]);

        Livewire::test(ListPackages::class)
            ->assertTableActionVisible('aviso_otra_vez', $paquete)
            ->callTableAction('aviso_otra_vez', $paquete)
            ->assertNotified('Aviso enviado');
    }

    public function test_si_el_aviso_no_sale_dice_por_que(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete(['destinatario_telefono' => '70000001']);
        $this->conAvisos()->shouldReceive('enviarAviso')->once()
            ->andReturn(['enviado' => false, 'motivo' => 'El destinatario pidió no recibir mensajes por este WhatsApp.']);

        Livewire::test(ListPackages::class)
            ->callTableAction('aviso_otra_vez', $paquete)
            ->assertNotified('No se pudo enviar el aviso');
    }

    public function test_el_aviso_otra_vez_no_esta_para_un_entregado_ni_sin_whatsapp(): void
    {
        $this->actingAs($this->usuario('admin'));
        $entregado = $this->paquete(['destinatario_telefono' => '70000001'], ['estado' => 'entregado']);
        $espera = $this->paquete(['destinatario_telefono' => '70000002']);
        $this->conAvisos()->shouldNotReceive('enviarAviso');

        Livewire::test(ListPackages::class)->assertTableActionHidden('aviso_otra_vez', $entregado);

        config(['encarbox.whatsapp_api_enabled' => false]);
        Livewire::test(ListPackages::class)->assertTableActionHidden('aviso_otra_vez', $espera);
    }

    public function test_al_corregir_el_celular_en_editar_se_ofrece_el_aviso_al_numero_nuevo(): void
    {
        $this->actingAs($this->usuario('admin'));
        $paquete = $this->paquete(['destinatario_telefono' => '70000001', 'ubicacion' => 'B4']);
        $this->conAvisos()->shouldReceive('enviarAviso')->once()
            ->withArgs(fn (Package $p): bool => $p->is($paquete) && $p->destinatario_telefono === '+59170000005')
            ->andReturn(['enviado' => true, 'motivo' => null]);

        $pagina = Livewire::test(EditPackage::class, ['record' => $paquete->getRouteKey()])
            ->fillForm(['destinatario_telefono' => '70000005'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Cambiaste el celular del destinatario');

        // El aviso no sale solo: recién con el botón
        $pagina->dispatch('aviso-al-numero-nuevo')->assertNotified('Aviso enviado');
    }

    public function test_guardar_sin_cambiar_el_celular_no_ofrece_el_aviso(): void
    {
        $this->actingAs($this->usuario('admin'));
        $paquete = $this->paquete(['destinatario_telefono' => '70000001', 'ubicacion' => 'B4']);
        $this->conAvisos()->shouldNotReceive('enviarAviso');

        // El mismo número escrito de otra forma es el mismo
        Livewire::test(EditPackage::class, ['record' => $paquete->getRouteKey()])
            ->fillForm(['destinatario_telefono' => '+591 7000 0001', 'costo_almacenaje' => 5])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotNotified('Cambiaste el celular del destinatario');
    }

    public function test_el_repartidor_no_puede_mandar_el_aviso_otra_vez(): void
    {
        $this->actingAs($this->usuario('repartidor'));
        $paquete = $this->paquete(['destinatario_telefono' => '70000001']);
        $this->conAvisos()->shouldNotReceive('enviarAviso');

        $this->assertFalse(\App\Filament\Resources\PackageResource::puedeAvisarOtraVez($paquete));

        try {
            \App\Filament\Resources\PackageResource::enviarAvisoOtraVez($paquete);
            $this->fail('El repartidor pudo enviar el aviso');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    /**
     * Con muchos paquetes (28 de noviembre: 45 de una vendedora), cada vuelta al servidor redibuja todo. «Más datos» se
     * dibuja recién al abrirlo, y escondido se guarda igual con sus valores de siempre; con algo que no es lo de siempre
     * (un frágil) se ve solo. El nombre y la descripción no van al servidor al salir del campo: las mayúsculas las pone
     * la página (public/js/registro.js) y el servidor al guardar.
     */
    public function test_con_muchos_paquetes_mas_datos_se_dibuja_al_abrirlo(): void
    {
        $this->actingAs($this->usuario('cajero'));

        [$pagina, $claves] = $this->formulario([
            $this->paqueteDelFormulario('maría fernández', '70000001'),
            $this->paqueteDelFormulario('JUAN PÉREZ', '70000002', ['fragil' => true]),
        ]);

        // Cerrado: los campos de «Más datos» del primero no están en la página; los del frágil, sí
        $html = $pagina->html();
        $this->assertStringNotContainsString("data.paquetes.{$claves[0]}.observaciones", $html);
        $this->assertStringContainsString("data.paquetes.{$claves[1]}.observaciones", $html);
        $this->assertStringContainsString('Más datos: bultos, cómo llegó, frágil, valores, carnet y observaciones', $html);

        // Al abrirlo, aparecen
        $pagina->set("data.paquetes.{$claves[0]}.mas_datos", true);
        $this->assertStringContainsString("data.paquetes.{$claves[0]}.observaciones", $pagina->html());
        $pagina->set("data.paquetes.{$claves[0]}.mas_datos", false);

        // Ni el nombre ni la descripción avisan al servidor al salir del campo
        $this->assertStringNotContainsString("wire:model.blur=\"data.paquetes.{$claves[0]}.destinatario_nombre\"", $html);
        $this->assertStringNotContainsString("wire:model.blur=\"data.paquetes.{$claves[0]}.descripcion\"", $html);

        $pagina->call('create')->assertHasNoFormErrors();

        $paquetes = Package::query()->orderBy('id')->get();
        $this->assertSame(['María Fernández', 'Juan Pérez'], $paquetes->pluck('destinatario_nombre')->all());
        // Lo de «Más datos» escondido se guardó con sus valores de siempre
        $this->assertSame(1, (int) $paquetes[0]->bultos);
        $this->assertSame('buen_estado', $paquetes[0]->estado_recepcion);
        $this->assertFalse((bool) $paquetes[0]->fragil);
        $this->assertTrue((bool) $paquetes[1]->fragil);
    }

    public function test_la_pagina_pone_las_mayusculas_y_no_avisa_lo_que_no_cambio(): void
    {
        $js = file_get_contents(public_path('js/registro.js'));

        $this->assertStringContainsString('window.EncarboxMayusculas', $js);
        $this->assertStringContainsString('stopImmediatePropagation', $js);
        // La regla es la de App\Support\Mayusculas: las mismas partículas
        $this->assertStringContainsString("['de', 'del', 'la', 'las', 'los', 'y', 'e']", $js);
    }
}
