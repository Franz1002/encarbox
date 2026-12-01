<?php

namespace Tests\Feature;

use App\Filament\Pages\MapaDomicilios;
use App\Filament\Resources\PackageResource\Pages\PaquetesEnOficina;
use App\Filament\Resources\PromocionResource;
use App\Filament\Resources\PromocionResource\Pages\ListPromociones;
use App\Models\Bitacora;
use App\Models\Package;
use App\Models\Promocion;
use App\Models\User;
use App\Services\Promociones;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Las promociones del domicilio (30 de noviembre, a pedido de Franz, con el paro del transporte): cada una con su
 * descuento (porcentaje, Bs menos o precio fijo) y su interruptor, una encendida a la vez. Encendida, «Cobrar»
 * sugiere el precio con el descuento y lo anota en el domicilio, y en Paquetes «Ofrecer promoción» abre el WhatsApp
 * de la oficina con el mensaje listo. Apagada, todo como antes.
 */
class PromocionesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $caja;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-30 10:00:00');
        $this->admin = $this->usuario('admin');
        $this->caja = $this->usuario('cajero');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function promocion(array $datos = [], bool $encendida = false): Promocion
    {
        $promocion = Promocion::create($datos + [
            'nombre' => 'Sin micros',
            'tipo' => 'monto',
            'valor' => 5,
            'mensaje' => Promociones::MENSAJE_INICIAL,
        ]);

        if ($encendida) {
            Promociones::encender($promocion, $this->admin);
        }

        return $promocion->fresh();
    }

    /** Un domicilio por cobrar cerca de la oficina: le toca el primer tramo (Bs 15). */
    private function porCobrar(): Package
    {
        return $this->paquete([], [
            'domicilio' => true,
            'domicilio_estado' => 'solicitado',
            'domicilio_lat' => -17.3880,
            'domicilio_lng' => -66.1560,
        ]);
    }

    public function test_el_precio_con_cada_tipo_de_descuento(): void
    {
        $monto = new Promocion(['tipo' => 'monto', 'valor' => 5]);
        $this->assertSame(10.0, Promociones::precio($monto, 15));
        $this->assertSame(20.0, Promociones::precio($monto, 25));
        // Nunca negativo
        $this->assertSame(0.0, Promociones::precio(new Promocion(['tipo' => 'monto', 'valor' => 50]), 15));

        // Un porcentaje se redondea a Bs 0,50
        $porcentaje = new Promocion(['tipo' => 'porcentaje', 'valor' => 30]);
        $this->assertSame(10.5, Promociones::precio($porcentaje, 15));
        $this->assertSame(17.5, Promociones::precio($porcentaje, 25));
        $this->assertSame(13.0, Promociones::precio(new Promocion(['tipo' => 'porcentaje', 'valor' => 15]), 15));

        // Un precio fijo nunca sube el precio de un tramo
        $fijo = new Promocion(['tipo' => 'precio', 'valor' => 10]);
        $this->assertSame(10.0, Promociones::precio($fijo, 25));
        $this->assertSame(8.0, Promociones::precio($fijo, 8));

        $this->assertSame('Bs 5 menos', Promociones::descuento($monto));
        $this->assertSame('30 % menos', Promociones::descuento($porcentaje));
        $this->assertSame('Precio fijo: Bs 10', Promociones::descuento($fijo));
        $this->assertSame(
            ['Hasta 4 km: Bs 15 → Bs 10', 'Hasta 8 km: Bs 20 → Bs 15', 'Hasta 12 km: Bs 25 → Bs 20'],
            Promociones::asiQueda($monto),
        );
        $this->assertSame(10.0, Promociones::desde($monto));
    }

    public function test_una_sola_encendida_y_queda_en_la_bitacora(): void
    {
        $this->actingAs($this->admin);
        $sinMicros = $this->promocion();
        $navidad = $this->promocion(['nombre' => 'Navidad', 'tipo' => 'porcentaje', 'valor' => 20]);

        Livewire::test(ListPromociones::class)
            ->call('updateTableColumnState', 'activa', (string) $sinMicros->id, true)
            ->assertNotified('Encendiste «Sin micros»');

        $this->assertTrue($sinMicros->fresh()->activa);
        $this->assertSame('Sin micros', Promociones::activa()?->nombre);

        // Encender otra apaga la de antes
        Livewire::test(ListPromociones::class)
            ->call('updateTableColumnState', 'activa', (string) $navidad->id, true);

        $this->assertFalse($sinMicros->fresh()->activa);
        $this->assertTrue($navidad->fresh()->activa);
        $this->assertSame(1, Promocion::query()->where('activa', true)->count());
        $this->assertSame($this->admin->id, $navidad->fresh()->activada_por);

        Livewire::test(ListPromociones::class)
            ->call('updateTableColumnState', 'activa', (string) $navidad->id, false)
            ->assertNotified('Apagaste «Navidad»');

        $this->assertNull(Promociones::activa());
        $this->assertSame([
            'Encendió la promoción «Sin micros»',
            'Apagó la promoción «Sin micros» al encender «Navidad»',
            'Encendió la promoción «Navidad»',
            'Apagó la promoción «Navidad»',
        ], Bitacora::query()->orderBy('id')->pluck('descripcion')->all());
    }

    public function test_caja_las_ve_pero_no_las_enciende_y_el_repartidor_ni_las_ve(): void
    {
        $promocion = $this->promocion();
        $this->actingAs($this->caja);

        Livewire::test(ListPromociones::class)
            ->assertOk()
            ->assertSee('Sin micros')
            ->assertSee('Bs 5 menos')
            // El interruptor está apagado para caja, y llamado igual no hace nada
            ->call('updateTableColumnState', 'activa', (string) $promocion->id, true);

        $this->assertFalse($promocion->fresh()->activa);
        $this->assertFalse(PromocionResource::canCreate());
        $this->assertFalse(PromocionResource::canEdit($promocion));
        $this->assertFalse(PromocionResource::canDelete($promocion));

        $this->actingAs($this->usuario('repartidor'));
        $this->get(PromocionResource::getUrl())->assertForbidden();
    }

    public function test_crear_y_cambiar_una_promocion_queda_en_la_bitacora(): void
    {
        $this->actingAs($this->admin);

        // Un tipo que no es de la lista o un porcentaje de más no se guardan
        Livewire::test(ListPromociones::class)
            ->callAction('create', data: ['nombre' => 'Rara', 'tipo' => 'regalo', 'valor' => 5, 'mensaje' => 'Hola'])
            ->assertHasActionErrors(['tipo' => 'in']);
        Livewire::test(ListPromociones::class)
            ->callAction('create', data: ['nombre' => 'Rara', 'tipo' => 'porcentaje', 'valor' => 150, 'mensaje' => 'Hola'])
            ->assertHasActionErrors(['valor']);

        Livewire::test(ListPromociones::class)
            ->callAction('create', data: ['nombre' => 'Sin micros', 'tipo' => 'monto', 'valor' => 5, 'mensaje' => 'Hola, {nombre}. Desde {desde}.'])
            ->assertHasNoActionErrors();

        $promocion = Promocion::query()->sole();
        // Se crea apagada: se enciende con el interruptor
        $this->assertFalse($promocion->activa);
        $this->assertSame('Creó la promoción «Sin micros»', Bitacora::query()->latest('id')->value('descripcion'));

        Livewire::test(ListPromociones::class)
            ->callTableAction('edit', $promocion, data: ['tipo' => 'porcentaje', 'valor' => 30])
            ->assertHasNoTableActionErrors();

        $anotada = Bitacora::query()->latest('id')->first();
        $this->assertSame('Cambió la promoción «Sin micros»', $anotada->descripcion);
        $this->assertSame([['campo' => 'Descuento', 'antes' => 'Bs 5 menos', 'despues' => '30 % menos']], $anotada->cambios);

        // Guardar sin cambiar nada no anota nada
        $antes = Bitacora::query()->count();
        Livewire::test(ListPromociones::class)->callTableAction('edit', $promocion->fresh());
        $this->assertSame($antes, Bitacora::query()->count());

        // Una que nunca se usó se puede borrar; una encendida, no
        $this->assertTrue(PromocionResource::canDelete($promocion->fresh()));
        Promociones::encender($promocion, $this->admin);
        $this->assertFalse(PromocionResource::canDelete($promocion->fresh()));
    }

    public function test_cobrar_sugiere_el_precio_con_la_promocion_y_la_anota(): void
    {
        $promocion = $this->promocion(encendida: true);
        $paquete = $this->porCobrar();
        $this->actingAs($this->caja);

        // En la ficha del mapa, el sugerido ya viene con el descuento
        Livewire::test(MapaDomicilios::class)
            ->call('cargar', now()->toDateString(), null)
            ->assertReturned(function ($datos) use ($paquete): bool {
                $parada = collect($datos)->firstWhere('id', $paquete->id);

                // Lo devuelto pasa por JSON: 10.0 llega como 10
                return (float) $parada['sugerido'] === 10.0 && $parada['promocion'] === 'Sin micros';
            });

        Livewire::test(MapaDomicilios::class)
            ->mountAction('cobrar', ['paquete' => $paquete->id])
            ->assertActionDataSet(['domicilio' => '10', 'con_promocion' => true, 'promocion' => $promocion->id])
            ->callMountedAction();

        $paquete->refresh();
        $this->assertSame('esperando_pago', $paquete->domicilio_estado);
        $this->assertEquals(10, (float) $paquete->domicilio_monto);
        $this->assertSame($promocion->id, (int) $paquete->domicilio_promocion_id);
        $this->assertSame(1, $promocion->domicilios()->count());

        // La ficha dice con qué promoción se cobró
        Livewire::test(MapaDomicilios::class)
            ->call('cargar', now()->toDateString(), null)
            ->assertReturned(fn ($datos): bool => collect($datos)->firstWhere('id', $paquete->id)['promocion_cobro'] === 'Sin micros');
    }

    public function test_sin_la_casilla_vuelve_el_precio_de_siempre_y_no_se_anota(): void
    {
        $this->promocion(encendida: true);
        $paquete = $this->porCobrar();
        $this->actingAs($this->caja);

        Livewire::test(MapaDomicilios::class)
            ->mountAction('cobrar', ['paquete' => $paquete->id])
            ->setActionData(['con_promocion' => false])
            ->assertActionDataSet(['domicilio' => '15'])
            ->callMountedAction();

        $paquete->refresh();
        $this->assertEquals(15, (float) $paquete->domicilio_monto);
        $this->assertNull($paquete->domicilio_promocion_id);
    }

    public function test_apagada_cobrar_queda_como_antes(): void
    {
        $this->promocion();
        $paquete = $this->porCobrar();
        $this->actingAs($this->caja);

        Livewire::test(MapaDomicilios::class)
            ->mountAction('cobrar', ['paquete' => $paquete->id])
            ->assertActionDataSet(['domicilio' => '15', 'promocion' => null])
            ->callMountedAction();

        $paquete->refresh();
        $this->assertEquals(15, (float) $paquete->domicilio_monto);
        $this->assertNull($paquete->domicilio_promocion_id);
    }

    public function test_precios_dice_el_de_cada_tramo_con_la_promocion(): void
    {
        $con = fn (string $tipo, float $valor): string => Promociones::listaDePrecios(new Promocion(['tipo' => $tipo, 'valor' => $valor]));

        // Los tramos de siempre: Bs 15, 20 y 25
        $this->assertSame('Bs 10, 15 o 20', $con('monto', 5));
        $this->assertSame('Bs 12, 16 o 20', $con('porcentaje', 20));
        // Un porcentaje con centavos, como los escribe el sistema
        $this->assertSame('Bs 13.50, 18 o 22.50', $con('porcentaje', 10));
        // Un precio fijo: todos cuestan lo mismo, sin repetirlo
        $this->assertSame('Bs 12', $con('precio', 12));
        // «u» antes de un número que se lee con «o»
        $this->assertSame('Bs 0, 3 u 8', $con('monto', 17));

        // Con dos tramos
        \App\Services\TarifaDomicilio::guardar(['tramos' => [['hasta_km' => 5, 'precio' => 15], ['hasta_km' => 10, 'precio' => 21]]]);
        $this->assertSame('Bs 10 o 16', $con('monto', 5));

        // {desde} sigue siendo el más bajo
        $promocion = new Promocion(['tipo' => 'monto', 'valor' => 5, 'mensaje' => 'Desde {desde}; por {precios}.']);
        $this->assertSame('Desde Bs 10; por Bs 10 o 16.', Promociones::mensaje($promocion, new Package(['destinatario_nombre' => 'Ana'])));
    }

    public function test_ofrecer_promocion_muestra_el_mensaje_y_ya_le_escribi_lo_anota_en_sus_paquetes(): void
    {
        $promocion = $this->promocion(encendida: true);
        $this->actingAs($this->caja);
        $paquete = $this->paquete(['codigo' => 'ENB-K3A7UV', 'destinatario_nombre' => 'María Fernández']);
        // Otro paquete de la misma persona (mismo celular) y uno de otra
        $otro = $this->paquete(['codigo' => 'ENB-OTRO01', 'destinatario_nombre' => 'María Fernández']);
        $ajeno = $this->paquete(['destinatario_telefono' => '+59170000002']);

        $mensaje = Promociones::mensaje($promocion, $paquete);
        $this->assertSame(
            'Hola, María. Le escribimos de Encarbox: su paquete ENB-K3A7UV lo espera en nuestra oficina. '
            . 'Como estos días no hay micros ni trufis, hasta el sábado 5 de diciembre se lo llevamos a su casa por Bs 10, 15 '
            . 'o 20 según la distancia, más el almacenaje de su paquete. Para pedirlo, toque «Quiero domicilio» en el mensaje '
            . 'de Encarbox (69769192) con el que le avisamos de su paquete. ¡Gracias!',
            $mensaje,
        );

        // Los precios no van escritos en el mensaje: salen del descuento de la promoción (Bs 3 menos: 12, 17 o 22)
        $this->assertStringContainsString('por Bs 12, 17 o 22 según la distancia', Promociones::mensaje($promocion->replicate()->fill(['valor' => 3]), $paquete));

        $pagina = Livewire::test(PaquetesEnOficina::class)
            ->assertActionVisible('promocion')
            ->assertTableActionVisible('ofrecer_promocion', $paquete)
            ->mountTableAction('ofrecer_promocion', $paquete)
            ->assertSee('Para María Fernández, al 70000001. También tiene en la oficina: ENB-OTRO01.')
            ->assertSee('https://wa.me/59170000001?text=' . rawurlencode($mensaje), false);

        $botones = $pagina->instance()->getMountedTableAction()->getVisibleModalFooterActions();
        $this->assertSame(['whatsapp', 'submit', 'cancel'], array_keys($botones));
        $this->assertTrue($botones['whatsapp']->shouldOpenUrlInNewTab());
        $this->assertSame('Ya le escribí', $botones['submit']->getLabel());

        $pagina->callMountedTableAction()
            ->assertNotified('Anotado: le ofreciste «Sin micros» a María Fernández');

        // Anotado en sus dos paquetes: no se le escribe dos veces
        $this->assertSame(2, $promocion->ofertas()->count());
        $this->assertFalse(Promociones::falta($otro->fresh(), $promocion));
        $this->assertTrue(Promociones::falta($ajeno, $promocion));
        $this->assertSame(1, Promociones::cuantosFaltan());

        Livewire::test(PaquetesEnOficina::class)
            ->assertTableActionHidden('ofrecer_promocion', $paquete)
            ->assertTableActionHidden('ofrecer_promocion', $otro)
            ->assertTableActionVisible('ofrecer_promocion', $ajeno)
            ->assertSee('Le ofreció ' . $this->caja->name . ' «Sin micros» el 30 de noviembre');

        // Un segundo «Ya le escribí» (con la ventana vieja) no anota nada
        $this->assertFalse(Promociones::anotar($paquete, $promocion, $this->admin));
        $this->assertSame(2, $promocion->ofertas()->count());
    }

    public function test_apagada_no_hay_nada_que_ofrecer(): void
    {
        $this->promocion();
        $this->actingAs($this->caja);
        $paquete = $this->paquete();

        Livewire::test(PaquetesEnOficina::class)
            ->assertActionHidden('promocion')
            ->assertTableActionHidden('ofrecer_promocion', $paquete);

        $this->assertSame(0, Promociones::cuantosFaltan());
    }

    public function test_solo_se_ofrece_a_los_que_esperan_en_la_oficina(): void
    {
        $promocion = $this->promocion(encendida: true);
        $enOficina = $this->paquete();
        $entregado = $this->paquete([], ['estado' => 'entregado']);
        $aDomicilio = $this->porCobrar();

        $this->assertTrue(Promociones::falta($enOficina, $promocion));
        $this->assertFalse(Promociones::falta($entregado, $promocion));
        $this->assertFalse(Promociones::falta($aDomicilio, $promocion));
        $this->assertFalse(Promociones::anotar($entregado, $promocion, $this->caja));
    }
}
