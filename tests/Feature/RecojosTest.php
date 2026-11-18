<?php

namespace Tests\Feature;

use App\Filament\Pages\MapaDomicilios;
use App\Filament\Pages\MiRuta;
use App\Filament\Resources\VendedorResource\Pages\ListVendedores;
use App\Models\Package;
use App\Models\Recojo;
use App\Models\User;
use App\Models\Vendedor;
use App\Services\Recojos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Los recojos de los vendedores (parte 5 del plan), como los aprobó Franz el 18 de noviembre: se programan en
 * Vendedores con el día y quién va; salen como paradas en Mi ruta y en el Mapa de domicilios, en la misma ruta que
 * las entregas, con su botón "Recogido". La ubicación es del vendedor, no es obligatoria y se marca una sola vez.
 */
class RecojosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $caja;

    private User $repartidor;

    private User $otroRepartidor;

    protected function setUp(): void
    {
        parent::setUp();
        // Un miércoles a media mañana
        Carbon::setTestNow('2026-11-18 10:00:00');

        $this->admin = $this->usuario('admin', ['name' => 'Admin de prueba']);
        $this->caja = $this->usuario('cajero', ['name' => 'Caja de prueba']);
        $this->repartidor = $this->usuario('repartidor', ['name' => 'Juan Pérez']);
        $this->otroRepartidor = $this->usuario('repartidor', ['name' => 'Repartidor dos']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un vendedor con su ubicación guardada (en Cochabamba, cerca de la oficina). */
    private function vendedor(string $telefono = '70000099', string $nombre = 'Tienda Sol', float $lat = -17.38, float $lng = -66.16): Vendedor
    {
        $vendedor = Vendedor::anotar($telefono, $nombre);
        $vendedor->forceFill(['lat' => $lat, 'lng' => $lng])->save();

        return $vendedor;
    }

    private function programar(Vendedor $vendedor, string $fecha, ?User $quien = null): Recojo
    {
        return Recojos::programar($vendedor, $fecha, ($quien ?? $this->repartidor)->id, null, $this->admin);
    }

    /** Un domicilio pagado, por entregar hoy, de un repartidor. */
    private function entrega(User $de): Package
    {
        return $this->paquete([], [
            'domicilio' => true,
            'domicilio_estado' => 'programado',
            'domicilio_monto' => 15,
            'domicilio_pagado_at' => now(),
            'almacenaje_pagado' => 3,
            'domicilio_fecha' => now()->toDateString(),
            'domicilio_repartidor_id' => $de->id,
            'domicilio_repartidor' => $de->name,
            'domicilio_lat' => -17.39,
            'domicilio_lng' => -66.16,
        ]);
    }

    /** Lo que devuelve un método de la página, como lo recibe su JavaScript. */
    private function devuelve(Testable $pagina, string $metodo, mixed ...$argumentos): mixed
    {
        $valor = null;
        $pagina->call($metodo, ...$argumentos)->assertReturned(function ($datos) use (&$valor) {
            $valor = $datos;

            return true;
        });

        return $valor;
    }

    /** Las paradas del mapa por su número ("r12" para un recojo), sin importar el orden. */
    private function ids(array $datos): array
    {
        return collect($datos)->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();
    }

    /** El texto de debajo del aviso que se mostró con ese título. Lo saca de la sesión, como el panel. */
    private function aviso(string $titulo): ?string
    {
        $aviso = collect(session()->pull('filament.notifications', []))->firstWhere('title', $titulo);
        $this->assertNotNull($aviso, "No se mostró «{$titulo}»");

        return $aviso['body'] ?? null;
    }

    public function test_programar_un_recojo_desde_vendedores_con_la_ubicacion_que_mando(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->actingAs($this->caja);

        Livewire::test(ListVendedores::class)
            ->assertSee('Programar recojo')
            ->assertTableActionHidden('cancelar_recojo', $vendedor)
            ->callTableAction('programar_recojo', $vendedor, data: [
                'fecha' => '2026-11-19',
                'repartidor_id' => $this->repartidor->id,
                'nota' => '3 cajas, preguntar por Ana',
                // Como lo abre WhatsApp Web al tocar una ubicación
                'ubicacion' => 'https://maps.google.com/maps?q=-17.3801234%2C-66.1601234&z=17&hl=es',
                'direccion' => 'Av. América casi Pando',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame('Jueves 19 de noviembre, con Juan Pérez.', $this->aviso('Recojo programado'));

        $recojo = Recojo::sole();
        $this->assertSame(
            ['pendiente', '2026-11-19', $this->repartidor->id, '3 cajas, preguntar por Ana', $this->caja->id],
            [$recojo->estado, $recojo->fecha->toDateString(), (int) $recojo->repartidor_id, $recojo->nota, (int) $recojo->programado_por]
        );

        // La ubicación queda en el vendedor, para todos sus recojos
        $vendedor->refresh();
        $this->assertSame(['-17.3801234', '-66.1601234', 'Av. América casi Pando'], [$vendedor->lat, $vendedor->lng, $vendedor->direccion]);

        // "Cambiar recojo": con lo de antes escrito y sin pedir otra vez la ubicación. Sigue siendo uno solo
        Livewire::test(ListVendedores::class)
            ->assertSee(['Cambiar recojo', 'Jueves 19 de noviembre', 'Con Juan Pérez'])
            ->assertTableActionVisible('cancelar_recojo', $vendedor->getKey())
            ->mountTableAction('programar_recojo', $vendedor->getKey())
            ->assertTableActionDataSet(['fecha' => '2026-11-19', 'repartidor_id' => $this->repartidor->id, 'nota' => '3 cajas, preguntar por Ana'])
            ->assertFormFieldDoesNotExist('ubicacion', 'mountedTableActionForm')
            ->setTableActionData(['fecha' => '2026-11-18', 'repartidor_id' => $this->otroRepartidor->id])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertSame('Hoy, con Repartidor dos.', $this->aviso('Recojo cambiado'));
        $this->assertSame(1, Recojo::count(), 'un vendedor tiene como mucho un recojo pendiente');
        $this->assertSame([$recojo->id, $this->otroRepartidor->id], [Recojo::sole()->id, (int) Recojo::sole()->repartidor_id]);
    }

    public function test_sin_ubicacion_se_programa_igual_y_se_marca_despues(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->actingAs($this->caja);

        Livewire::test(ListVendedores::class)
            ->callTableAction('programar_recojo', $vendedor, data: ['fecha' => '2026-11-18', 'repartidor_id' => $this->repartidor->id])
            ->assertHasNoTableActionErrors()
            ->assertSee('Con Juan Pérez · Falta su ubicación');

        $this->assertSame('Hoy, con Juan Pérez. Falta su ubicación: márcala en el Mapa de domicilios o en «Ubicación».', $this->aviso('Recojo programado'));
        $this->assertFalse($vendedor->fresh()->tieneUbicacion());

        // En "Ubicación" sí es obligatoria, y un enlace corto (maps.app.goo.gl) no trae las coordenadas
        Livewire::test(ListVendedores::class)
            ->callTableAction('ubicacion', $vendedor, data: ['ubicacion' => ''])
            ->assertHasTableActionErrors(['ubicacion' => 'required'])
            ->assertSee('Pega el enlace de Google Maps o las coordenadas.')
            ->setTableActionData(['ubicacion' => 'https://maps.app.goo.gl/AbCdEf123'])
            ->callMountedTableAction()
            ->assertHasTableActionErrors(['ubicacion'])
            ->assertSee('Ese enlace no trae la ubicación')
            ->setTableActionData(['ubicacion' => '-17.3801, -66.1601', 'direccion' => 'Mercado 25 de Mayo, puesto 14'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified('Ubicación guardada')
            ->assertDontSee('Falta su ubicación');

        $vendedor->refresh();
        $this->assertSame(['-17.3801000', '-66.1601000', 'Mercado 25 de Mayo, puesto 14'], [$vendedor->lat, $vendedor->lng, $vendedor->direccion]);
    }

    public function test_al_programar_pide_el_dia_y_quien_va(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->actingAs($this->caja);

        Livewire::test(ListVendedores::class)
            ->callTableAction('programar_recojo', $vendedor, data: [
                'fecha' => '2026-11-17',
                'repartidor_id' => null,
                'nota' => str_repeat('a', 201),
                'ubicacion' => 'https://maps.app.goo.gl/AbCdEf123',
            ])
            ->assertHasTableActionErrors(['fecha' => 'after_or_equal', 'repartidor_id' => 'required', 'nota' => 'max', 'ubicacion'])
            ->assertSee(['Elige hoy o un día que viene.', 'Elige quién va a recogerlo.', 'La nota puede tener hasta 200 letras.', 'Ese enlace no trae la ubicación']);

        // Alguien que no reparte (escrito a mano desde la consola del navegador): no se programa
        Livewire::test(ListVendedores::class)
            ->callTableAction('programar_recojo', $vendedor, data: ['fecha' => '2026-11-18', 'repartidor_id' => $this->caja->id])
            ->assertNotified('Elige quién va a recogerlo');

        $this->assertSame(0, Recojo::count());
    }

    public function test_la_ubicacion_sale_del_enlace_de_google_maps_o_de_las_coordenadas(): void
    {
        $esperado = ['lat' => -17.3801234, 'lng' => -66.1601234];

        foreach ([
            'https://maps.google.com/maps?q=-17.3801234%2C-66.1601234&z=17&hl=es',
            'https://www.google.com/maps?q=-17.3801234,-66.1601234',
            'https://www.google.com/maps/place/Tienda+Sol/@-17.3801234,-66.1601234,17z/data=!3m1!4b1',
            'geo:-17.3801234,-66.1601234',
            '-17.3801234, -66.1601234',
            '  -17.3801234,-66.1601234  ',
        ] as $texto) {
            $this->assertSame($esperado, Recojos::ubicacionDe($texto), $texto);
        }

        // Un enlace corto no trae las coordenadas, La Paz y Santa Cruz quedan fuera, y una dirección escrita no es una ubicación
        foreach (['https://maps.app.goo.gl/AbCdEf123', '-16.5000, -68.1500', '-17.7833, -63.1821', 'Av. América casi Pando', '', null] as $texto) {
            $this->assertNull(Recojos::ubicacionDe($texto), (string) $texto);
        }
    }

    public function test_cancelar_un_recojo(): void
    {
        $vendedor = $this->vendedor();
        $recojo = $this->programar($vendedor, '2026-11-18');
        $this->actingAs($this->caja);

        Livewire::test(ListVendedores::class)
            ->assertTableActionVisible('cancelar_recojo', $vendedor)
            ->callTableAction('cancelar_recojo', $vendedor)
            ->assertNotified('Recojo cancelado')
            ->assertTableActionHidden('cancelar_recojo', $vendedor->getKey())
            ->assertSee('Programar recojo');

        $this->assertSame('cancelado', $recojo->fresh()->estado);

        // Sale del mapa y de Mi ruta
        $this->actingAs($this->admin);
        $this->assertSame([], $this->devuelve(Livewire::test(MapaDomicilios::class), 'cargar', '2026-11-18', ''));
        $this->actingAs($this->repartidor);
        $this->assertSame([], $this->devuelve(Livewire::test(MiRuta::class), 'misDomicilios', '2026-11-18'));

        // Y se le puede programar otro
        $otro = $this->programar($vendedor->fresh(), '2026-11-19');
        $this->assertNotSame($recojo->id, $otro->id);
        $this->assertTrue(Recojos::pendiente($vendedor)->is($otro));

        // Solo se cancela lo pendiente: ni dos veces ni uno ya recogido
        $this->assertFalse(Recojos::cancelar($recojo->fresh()));
        Recojos::recoger($otro, $this->repartidor);
        $this->assertFalse(Recojos::cancelar($otro));
        $this->assertSame('recogido', $otro->fresh()->estado);
    }

    public function test_los_recojos_salen_en_el_mapa_en_la_misma_ruta_que_las_entregas(): void
    {
        $entrega = $this->entrega($this->repartidor);
        $deHoy = Recojos::programar($this->vendedor(), '2026-11-18', $this->repartidor->id, 'Preguntar por Ana', $this->admin);
        $sinUbicacion = $this->programar(Vendedor::anotar('70000098', 'Bazar Luna'), '2026-11-18');
        $atrasado = $this->programar($this->vendedor('70000097', 'Ropa Mía', -17.40, -66.15), '2026-11-17', $this->otroRepartidor);
        $manana = $this->programar($this->vendedor('70000096', 'Zapatos Kim', -17.41, -66.14), '2026-11-19');
        $cancelado = $this->programar($this->vendedor('70000095', 'Libros Paz', -17.42, -66.13), '2026-11-18');
        Recojos::cancelar($cancelado);
        $recogido = $this->programar($this->vendedor('70000094', 'Joyas Sur', -17.43, -66.12), '2026-11-18');
        Recojos::recoger($recogido, $this->repartidor);

        $this->actingAs($this->admin);
        $pagina = Livewire::test(MapaDomicilios::class);
        $hoy = collect($this->devuelve($pagina, 'cargar', '2026-11-18', ''));

        // Hoy: la entrega, los recojos de hoy (con y sin ubicación), el atrasado y el que ya se recogió. Nunca el cancelado
        $this->assertSame(
            $this->ids([['id' => $entrega->id], ['id' => 'r' . $deHoy->id], ['id' => 'r' . $sinUbicacion->id], ['id' => 'r' . $atrasado->id], ['id' => 'r' . $recogido->id]]),
            $this->ids($hoy->all())
        );

        // En la misma ruta: la entrega y los recojos por recoger que tienen ubicación, numerados juntos
        $this->assertSame([1, 2, 3], $hoy->whereIn('id', [$entrega->id, 'r' . $deHoy->id, 'r' . $atrasado->id])->pluck('parada')->sort()->values()->all());

        $parada = $hoy->firstWhere('id', 'r' . $deHoy->id);
        $this->assertSame(
            ['recojo', 'recojo', $deHoy->id, 'Recojo', 'Tienda Sol', 'Preguntar por Ana', -17.38, -66.16, 'tel:+59170000099', 'https://wa.me/59170000099', 'Juan Pérez', false, true, true],
            [$parada['tipo'], $parada['estado'], $parada['recojo'], $parada['codigo'], $parada['nombre'], $parada['nota'], $parada['lat'], $parada['lng'],
                $parada['llamar'], $parada['whatsapp'], $parada['repartidor'], $parada['atrasado'], $parada['recoger'], $parada['asignar']]
        );
        $this->assertStringContainsString('destination=-17.38', $parada['llegar']);

        $this->assertTrue($hoy->firstWhere('id', 'r' . $atrasado->id)['atrasado']);
        $this->assertSame([null, null], [$hoy->firstWhere('id', 'r' . $sinUbicacion->id)['lat'], $hoy->firstWhere('id', 'r' . $sinUbicacion->id)['parada']]);
        $yaRecogido = $hoy->firstWhere('id', 'r' . $recogido->id);
        $this->assertSame(['recogido', null, '10:00', false], [$yaRecogido['estado'], $yaRecogido['parada'], $yaRecogido['recogido'], $yaRecogido['recoger']]);

        // Mañana, el de mañana; el día que era, el atrasado; y con el filtro de repartidor, solo los suyos
        $this->assertSame(['r' . $manana->id], $this->ids($this->devuelve($pagina, 'cargar', '2026-11-19', '')));
        $this->assertSame(['r' . $atrasado->id], $this->ids($this->devuelve($pagina, 'cargar', '2026-11-17', '')));
        $this->assertSame(['r' . $atrasado->id], $this->ids($this->devuelve($pagina, 'cargar', '2026-11-18', (string) $this->otroRepartidor->id)));
        $this->assertSame([], $this->ids($this->devuelve($pagina, 'cargar', '2026-11-18', 'sin')));

        // Caja lo ve y lo asigna, pero no lo marca: no reparte
        $this->actingAs($this->caja);
        $deCaja = collect($this->devuelve(Livewire::test(MapaDomicilios::class), 'cargar', '2026-11-18', ''))->firstWhere('id', 'r' . $deHoy->id);
        $this->assertSame([false, true], [$deCaja['recoger'], $deCaja['asignar']]);
    }

    public function test_las_paginas_del_mapa_traen_lo_de_los_recojos(): void
    {
        $this->actingAs($this->admin);
        $this->get('/admin/mapa-domicilios')->assertOk()->assertSee(['Por recoger', 'Sí, recogidos'], false);

        $this->actingAs($this->repartidor);
        $this->get('/admin/mi-ruta')->assertOk()->assertSee(['Por recoger', 'Sí, ya los recogí'], false);
    }

    public function test_en_mi_ruta_salen_mis_recojos_y_marco_recogido_solo_los_mios(): void
    {
        $mio = $this->programar($this->vendedor(), '2026-11-18');
        $ajeno = $this->programar($this->vendedor('70000098', 'Bazar Luna', -17.40, -66.15), '2026-11-18', $this->otroRepartidor);
        $this->programar($this->vendedor('70000097', 'Ropa Mía', -17.41, -66.14), '2026-11-19');

        $this->actingAs($this->repartidor);
        $pagina = Livewire::test(MiRuta::class);
        $datos = $this->devuelve($pagina, 'misDomicilios', '2026-11-18');

        $this->assertSame(['r' . $mio->id], array_column($datos, 'id'));
        $this->assertSame([1, true, false], [$datos[0]['parada'], $datos[0]['recoger'], $datos[0]['asignar']]);

        // El botón "Mañana" cuenta también el recojo de mañana
        $pagina->call('cuantosTengo', '2026-11-19')->assertReturned(1);

        // El de otro no lo marca, ni lo ubica ni lo asigna, aunque lo pida desde la consola del navegador
        $pagina->call('recogido', $ajeno->id)->assertReturned(false)->assertNotified('Tu rol no puede hacer eso');
        $pagina->call('ubicarRecojo', $mio->id, -17.39, -66.15)->assertReturned(false)->assertNotified('Tu rol no puede hacer eso');
        $pagina->call('asignarRecojo', $ajeno->id, $this->repartidor->id)->assertReturned(false)->assertNotified('Tu rol no puede hacer eso');
        $this->assertSame(['pendiente', $this->otroRepartidor->id], [$ajeno->fresh()->estado, (int) $ajeno->fresh()->repartidor_id]);

        // El suyo sí: queda quién y cuándo, y pasa a terminados
        Carbon::setTestNow('2026-11-18 11:20:00');
        $pagina->call('recogido', $mio->id)->assertReturned(true)->assertNotified('Recogido: Tienda Sol');

        $mio->refresh();
        $this->assertSame(['recogido', '2026-11-18 11:20:00', $this->repartidor->id], [$mio->estado, $mio->recogido_at->toDateTimeString(), (int) $mio->recogido_por]);

        $datos = $this->devuelve($pagina, 'misDomicilios', '2026-11-18');
        $this->assertSame(['recogido', null, '11:20', false], [$datos[0]['estado'], $datos[0]['parada'], $datos[0]['recogido'], $datos[0]['recoger']]);

        // Dos veces cuenta una
        $pagina->call('recogido', $mio->id)->assertReturned(false)->assertNotified('Ese recojo ya no estaba pendiente');

        // Caja no reparte: no lo marca. El administrador, el de cualquiera
        $this->actingAs($this->caja);
        Livewire::test(MapaDomicilios::class)->call('recogido', $ajeno->id)->assertReturned(false)->assertNotified('Tu rol no puede hacer eso');
        $this->assertSame('pendiente', $ajeno->fresh()->estado);

        $this->actingAs($this->admin);
        Livewire::test(MapaDomicilios::class)->call('recogido', $ajeno->id)->assertReturned(true)->assertNotified('Recogido: Bazar Luna');
        $this->assertSame($this->admin->id, (int) $ajeno->fresh()->recogido_por);
    }

    public function test_desde_el_mapa_se_ubica_al_vendedor_y_se_asigna_quien_va(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $recojo = $this->programar($vendedor, '2026-11-18');
        $this->actingAs($this->caja);
        $pagina = Livewire::test(MapaDomicilios::class);

        // Fuera de Cochabamba, no
        $pagina->call('ubicarRecojo', $recojo->id, -16.5, -68.15)->assertReturned(false)->assertNotified('No se pudo guardar la ubicación');
        $this->assertFalse($vendedor->fresh()->tieneUbicacion());

        $pagina->call('ubicarRecojo', $recojo->id, -17.3801234567, -66.1601234567)->assertReturned(true)->assertNotified('Ubicación guardada');
        $this->assertSame(['-17.3801235', '-66.1601235'], [$vendedor->fresh()->lat, $vendedor->fresh()->lng]);

        // Queda para sus siguientes recojos
        Recojos::recoger($recojo, $this->repartidor);
        $siguiente = $this->programar($vendedor->fresh(), '2026-11-25');
        $this->assertSame(-17.3801235, Recojos::paraParada($siguiente->fresh())['lat']);

        // Quién va: solo alguien que reparte, o nadie
        $pagina->call('asignarRecojo', $siguiente->id, $this->caja->id)->assertReturned(false)->assertNotified('No se pudo asignar');
        $pagina->call('asignarRecojo', $siguiente->id, $this->otroRepartidor->id)->assertReturned(true)->assertNotified('Recojo asignado a Repartidor dos');
        $this->assertSame($this->otroRepartidor->id, (int) $siguiente->fresh()->repartidor_id);
        $pagina->call('asignarRecojo', $siguiente->id, null)->assertReturned(true)->assertNotified('Recojo sin repartidor');
        $this->assertNull($siguiente->fresh()->repartidor_id);

        // Uno ya recogido no se cambia
        $pagina->call('asignarRecojo', $recojo->id, $this->otroRepartidor->id)->assertReturned(false)->assertNotified('No se pudo asignar');
        $this->assertSame($this->repartidor->id, (int) $recojo->fresh()->repartidor_id);
    }

    public function test_el_texto_del_recojo_en_vendedores(): void
    {
        $vendedor = $this->vendedor();
        $recojo = $this->programar($vendedor, '2026-11-18');

        $this->assertSame('Hoy, con Juan Pérez', Recojos::texto($recojo->load('repartidor')));
        $this->assertSame('Jueves 19 de noviembre, con Juan Pérez', Recojos::texto(tap($recojo)->update(['fecha' => '2026-11-19'])->load('repartidor')));
        $this->assertSame('Atrasado: era el lunes 16 de noviembre, con Juan Pérez', Recojos::texto(tap($recojo)->update(['fecha' => '2026-11-16'])->load('repartidor')));
        $this->assertSame('Hoy, sin nadie asignado', Recojos::texto(tap($recojo)->update(['fecha' => '2026-11-18', 'repartidor_id' => null])->load('repartidor')));

        // En la lista de Vendedores, el atrasado se ve como tal
        $recojo->update(['fecha' => '2026-11-16', 'repartidor_id' => $this->repartidor->id]);
        $this->actingAs($this->caja);
        Livewire::test(ListVendedores::class)->assertSee(['Atrasado: era el lunes 16 de noviembre', 'Con Juan Pérez']);

        // Sin nadie asignado (se le quitó en el mapa), lo dice
        $recojo->update(['repartidor_id' => null]);
        Livewire::test(ListVendedores::class)->assertSee('Sin nadie asignado');
    }
}
