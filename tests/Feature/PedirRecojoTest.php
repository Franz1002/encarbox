<?php

namespace Tests\Feature;

use App\Filament\Pages\MapaDomicilios;
use App\Filament\Resources\VendedorResource\Pages\ListVendedores;
use App\Models\Recojo;
use App\Models\User;
use App\Models\Vendedor;
use App\Notifications\AvisoPanel;
use App\Services\Avisos\AvisosPanel;
use App\Services\PedirRecojo;
use App\Services\Recojos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * «Pedir recojo» desde el enlace del vendedor (27 de noviembre, a pedido de Franz, con las opciones recomendadas): el
 * día (nunca el mismo día: desde mañana, de lunes a sábado), mañana o tarde, cuántos paquetes, dónde y una nota. Queda
 * como un recojo sin repartidor, llega a la campana y la oficina elige quién va y se lo confirma por WhatsApp. Mientras
 * nadie va, el vendedor lo puede cambiar o cancelar.
 */
class PedirRecojoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $caja;

    private User $repartidor;

    protected function setUp(): void
    {
        parent::setUp();
        // Un viernes a media mañana
        Carbon::setTestNow('2026-11-27 10:00:00');

        $this->admin = $this->usuario('admin', ['name' => 'Admin de prueba']);
        $this->caja = $this->usuario('cajero', ['name' => 'Caja de prueba']);
        $this->repartidor = $this->usuario('repartidor', ['name' => 'Juan Pérez']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Lo que manda el formulario, con la ubicación del GPS del celular. */
    private function pedido(array $cambios = []): array
    {
        return $cambios + [
            'fecha' => '2026-11-28',
            'franja' => 'tarde',
            'paquetes' => '12',
            'lat' => '-17.3801234',
            'lng' => '-66.1601234',
            'enlace_mapa' => '',
            'direccion' => 'Av. América casi Pando, tienda verde',
            'nota' => 'Tocar el timbre de arriba',
        ];
    }

    /** Los avisos de la campana sin ver, de quien sea, por tipo. */
    private function avisosSinVer(string $tipo): \Illuminate\Support\Collection
    {
        return DatabaseNotification::query()->where('type', AvisoPanel::class)->whereNull('read_at')->get()
            ->filter(fn (DatabaseNotification $n): bool => (AvisosPanel::aviso($n)['tipo'] ?? null) === $tipo)
            ->values();
    }

    public function test_los_dias_son_desde_manana_de_lunes_a_sabado(): void
    {
        $this->assertSame([
            '2026-11-28' => 'Mañana, sábado 28 de noviembre',
            '2026-11-30' => 'Lunes 30 de noviembre',
            '2026-12-01' => 'Martes 1 de diciembre',
            '2026-12-02' => 'Miércoles 2 de diciembre',
            '2026-12-03' => 'Jueves 3 de diciembre',
            '2026-12-04' => 'Viernes 4 de diciembre',
        ], PedirRecojo::dias());

        // En la página: el formulario, con sus pedidos anotados como cuántos son
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        $this->get($vendedor->url())
            ->assertOk()
            ->assertSee('Recojo de sus pedidos')
            ->assertSee('Pedir un recojo')
            ->assertSee('Mañana, sábado 28 de noviembre')
            ->assertDontSee('Domingo 29')
            ->assertSee('Es sin costo desde 10 pedidos', false)
            ->assertSee(route('vendedor.recojo.pedir', ['enlace' => $vendedor->enlace]), false);
    }

    public function test_el_vendedor_pide_un_recojo_y_le_llega_a_la_oficina(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        $this->post(route('vendedor.recojo.pedir', ['enlace' => $vendedor->enlace]), $this->pedido())
            ->assertRedirect($vendedor->url() . '#recojo')
            ->assertSessionHas('recojo_aviso', 'Listo, pidió su recojo para el sábado 28 de noviembre, en la tarde. Le escribiremos por WhatsApp para confirmarlo.');

        $recojo = Recojo::sole();
        $this->assertSame(
            ['pendiente', '2026-11-28', null, 'tarde', 12, 'Tocar el timbre de arriba'],
            [$recojo->estado, $recojo->fecha->toDateString(), $recojo->repartidor_id, $recojo->franja, $recojo->paquetes, $recojo->nota]
        );
        $this->assertNotNull($recojo->pedido_at);

        // La ubicación queda en el vendedor, para sus recojos
        $vendedor->refresh();
        $this->assertSame([-17.3801234, -66.1601234, 'Av. América casi Pando, tienda verde'], [(float) $vendedor->lat, (float) $vendedor->lng, $vendedor->direccion]);

        // La campana de administradores y caja; el repartidor no tiene campana
        $avisos = $this->avisosSinVer(PedirRecojo::AVISO);
        $this->assertEqualsCanonicalizing([$this->admin->id, $this->caja->id], $avisos->pluck('notifiable_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame('Tienda Sol pidió un recojo', html_entity_decode($avisos->first()->data['title']));
        $this->assertStringContainsString('sábado 28 de noviembre, en la tarde: 12 paquetes', html_entity_decode($avisos->first()->data['body']));

        // Su página dice cómo va, y le deja cambiarlo o cancelarlo
        $this->get($vendedor->url())
            ->assertSee('Pidió un recojo para el sábado 28 de noviembre, en la tarde')
            ->assertSee('12 paquetes. Le escribiremos por WhatsApp para confirmarlo.')
            ->assertSee('Cambiar el día o los datos')
            ->assertSee('Cancelar el recojo')
            ->assertDontSee('Pedir un recojo</summary>', false);

        // En Vendedores, falta elegir quién va
        $this->actingAs($this->caja);
        Livewire::test(ListVendedores::class)
            ->assertSee('Elegir quién va')
            ->assertSee('Sin nadie asignado · Lo pidió el vendedor · en la tarde · 12 paquetes');
    }

    public function test_lo_que_falta_o_esta_mal_se_le_dice_de_usted(): void
    {
        // Muchos intentos seguidos: sin el límite de 10 por minuto de la ruta (lo prueba test_la_ruta_tiene_su_limite)
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $pedir = fn (array $cambios) => $this->post(route('vendedor.recojo.pedir', ['enlace' => $vendedor->enlace]), $this->pedido($cambios));

        // Hoy no (lo eligió Franz), el domingo tampoco, ni más de 7 días adelante
        foreach (['2026-11-27', '2026-11-29', '2026-12-05', ''] as $fecha) {
            $pedir(['fecha' => $fecha])->assertSessionHasErrorsIn('recojo', ['fecha']);
        }

        $pedir(['franja' => 'noche'])->assertSessionHasErrorsIn('recojo', ['franja']);
        $pedir(['paquetes' => ''])->assertSessionHasErrorsIn('recojo', ['paquetes' => 'Díganos cuántos paquetes son.']);
        $pedir(['paquetes' => '0'])->assertSessionHasErrorsIn('recojo', ['paquetes']);
        $pedir(['paquetes' => 'doce'])->assertSessionHasErrorsIn('recojo', ['paquetes']);
        $pedir(['nota' => str_repeat('a', 201)])->assertSessionHasErrorsIn('recojo', ['nota']);

        // Un GPS fuera de Cochabamba, o un enlace corto que no trae la ubicación
        $pedir(['lat' => '-16.5', 'lng' => '-68.15'])->assertSessionHasErrorsIn('recojo', ['ubicacion']);
        $pedir(['lat' => '', 'lng' => '', 'enlace_mapa' => 'https://maps.app.goo.gl/AbCdEf123'])->assertSessionHasErrorsIn('recojo', ['enlace_mapa']);

        // Sin nada de dónde, y sin nada guardado de antes
        $pedir(['lat' => '', 'lng' => '', 'direccion' => ''])
            ->assertSessionHasErrorsIn('recojo', ['ubicacion' => 'Díganos dónde pasamos: use su ubicación actual, pegue el enlace de Google Maps o escriba la dirección.']);

        $this->assertSame(0, Recojo::count());

        // La página vuelve con el formulario abierto y lo que había escrito
        $pedir(['paquetes' => ''])->assertRedirect($vendedor->url() . '#recojo');
        $this->get($vendedor->url())->assertSee('<details class="ven-rec-desplegable ven-rec-pedir"  open >', false)->assertSee('Tocar el timbre de arriba');

        // Con su ubicación ya guardada, no hace falta otra; con el enlace de Google Maps, también
        $vendedor->forceFill(['lat' => -17.38, 'lng' => -66.16])->save();
        $pedir(['lat' => '', 'lng' => '', 'direccion' => ''])->assertSessionHasNoErrors();
        $this->assertSame(1, Recojo::count());
    }

    public function test_mientras_nadie_va_lo_puede_cambiar_y_el_aviso_dice_lo_nuevo(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $url = route('vendedor.recojo.pedir', ['enlace' => $vendedor->enlace]);

        $this->post($url, $this->pedido());
        $this->post($url, $this->pedido(['fecha' => '2026-11-30', 'franja' => 'manana', 'paquetes' => '15']))
            ->assertSessionHas('recojo_aviso', 'Listo, su recojo ahora es para el lunes 30 de noviembre, en la mañana. Le escribiremos por WhatsApp para confirmarlo.');

        // El mismo recojo, no otro
        $recojo = Recojo::sole();
        $this->assertSame(['2026-11-30', 'manana', 15], [$recojo->fecha->toDateString(), $recojo->franja, $recojo->paquetes]);

        // Un aviso por persona, el de ahora
        $avisos = $this->avisosSinVer(PedirRecojo::AVISO);
        $this->assertCount(2, $avisos);
        $this->assertSame(['Tienda Sol cambió su recojo'], $avisos->map(fn ($n) => html_entity_decode($n->data['title']))->unique()->values()->all());
        $this->assertStringContainsString('Ahora es para el lunes 30 de noviembre, en la mañana: 15 paquetes', html_entity_decode($avisos->first()->data['body']));
    }

    public function test_la_oficina_elige_quien_va_y_se_lo_confirma_por_whatsapp(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->post(route('vendedor.recojo.pedir', ['enlace' => $vendedor->enlace]), $this->pedido());
        $recojo = Recojo::sole();

        $this->actingAs($this->caja);
        Livewire::test(ListVendedores::class)
            ->mountTableAction('programar_recojo', $vendedor->getKey())
            ->assertTableActionDataSet(['fecha' => '2026-11-28', 'repartidor_id' => null, 'nota' => 'Tocar el timbre de arriba'])
            ->setTableActionData(['repartidor_id' => $this->repartidor->id])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        // El aviso trae «Confirmarle por WhatsApp», con el mensaje ya escrito
        $aviso = collect(session()->pull('filament.notifications', []))->firstWhere('title', 'Recojo programado');
        $this->assertNotNull($aviso);
        $mensaje = 'Hola, Tienda Sol. Le escribimos de Encarbox: pasamos a recoger sus pedidos el sábado 28 de noviembre, en la tarde. ¡Gracias!';
        $this->assertSame('https://wa.me/59170000099?text=' . rawurlencode($mensaje), $aviso['actions'][0]['url'] ?? null);
        $this->assertSame($mensaje, PedirRecojo::mensajeConfirmacion($recojo->refresh()));

        // Ya tiene quién va: lo de la campana se apaga solo, para todos
        $this->assertSame((int) $this->repartidor->id, (int) $recojo->repartidor_id);
        AvisosPanel::apagarResueltos();
        $this->assertCount(0, $this->avisosSinVer(PedirRecojo::AVISO));

        // Y queda «Confirmarle el recojo por WhatsApp» en los tres puntos
        Livewire::test(ListVendedores::class)->assertTableActionVisible('confirmar_recojo', $vendedor);

        // Su página: confirmado, con el primer nombre de quien va; cambiarlo, por WhatsApp
        $this->get($vendedor->url())
            ->assertSee('Pasamos a recoger sus pedidos el sábado 28 de noviembre, en la tarde')
            ->assertSee('Los recoge Juan.')
            ->assertDontSee('Los recoge Juan Pérez')
            ->assertSee('Escríbanos por WhatsApp')
            ->assertDontSee('Cambiar el día o los datos');

        // Ya no lo puede cambiar ni cancelar desde su página
        $this->post(route('vendedor.recojo.pedir', ['enlace' => $vendedor->enlace]), $this->pedido(['fecha' => '2026-11-30']))
            ->assertSessionHasErrorsIn('recojo', ['general' => 'Ya tiene un recojo programado para el sábado 28 de noviembre. Si necesita cambiarlo, escríbanos por WhatsApp.']);
        $this->post(route('vendedor.recojo.cancelar', ['enlace' => $vendedor->enlace]))
            ->assertSessionHasErrorsIn('recojo', ['general']);
        $this->assertSame(['pendiente', '2026-11-28'], [$recojo->refresh()->estado, $recojo->fecha->toDateString()]);

        // En Mi ruta y en el mapa, la nota para quien va lleva lo que pidió
        $parada = Recojos::paraParada($recojo->load('vendedor', 'repartidor'));
        $this->assertSame('En la tarde · 12 paquetes · Tocar el timbre de arriba', $parada['nota']);
    }

    public function test_un_recojo_que_programo_la_oficina_no_lo_cambia_el_vendedor(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        Recojos::programar($vendedor, '2026-11-28', $this->repartidor->id, null, $this->admin);

        $this->post(route('vendedor.recojo.pedir', ['enlace' => $vendedor->enlace]), $this->pedido(['fecha' => '2026-11-30']))
            ->assertSessionHasErrorsIn('recojo', ['general']);
        $this->assertSame(1, Recojo::count());
        $this->assertNull(Recojo::sole()->pedido_at);
        $this->assertCount(0, $this->avisosSinVer(PedirRecojo::AVISO));

        $this->get($vendedor->url())->assertSee('Pasamos a recoger sus pedidos el sábado 28 de noviembre');
    }

    public function test_lo_cancela_mientras_nadie_va_y_la_oficina_lo_sabe(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->post(route('vendedor.recojo.pedir', ['enlace' => $vendedor->enlace]), $this->pedido());

        $this->post(route('vendedor.recojo.cancelar', ['enlace' => $vendedor->enlace]))
            ->assertRedirect($vendedor->url() . '#recojo')
            ->assertSessionHas('recojo_aviso', 'Listo, canceló su recojo. Si lo necesita, puede pedirlo de nuevo cuando quiera.');

        $this->assertSame('cancelado', Recojo::sole()->estado);

        // El aviso del pedido se va; llega el de la cancelación, que se queda hasta que alguien lo ve
        $this->assertCount(0, $this->avisosSinVer(PedirRecojo::AVISO));
        $cancelados = $this->avisosSinVer(PedirRecojo::AVISO_CANCELADO);
        $this->assertCount(2, $cancelados);
        $this->assertSame('Tienda Sol canceló su recojo', html_entity_decode($cancelados->first()->data['title']));
        AvisosPanel::apagarResueltos();
        $this->assertCount(2, $this->avisosSinVer(PedirRecojo::AVISO_CANCELADO));

        // Puede pedir otro
        $this->get($vendedor->url())->assertSee('Pedir un recojo');
        $this->post(route('vendedor.recojo.cancelar', ['enlace' => $vendedor->enlace]))
            ->assertSessionHasErrorsIn('recojo', ['general' => 'No tiene un recojo pedido.']);
    }

    public function test_despues_de_recogerlo_su_pagina_lo_dice(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->post(route('vendedor.recojo.pedir', ['enlace' => $vendedor->enlace]), $this->pedido());
        $recojo = Recojo::sole();
        Recojos::programar($vendedor, '2026-11-28', $this->repartidor->id, null, $this->admin);

        Carbon::setTestNow('2026-11-28 15:20:00');
        Recojos::recoger($recojo, $this->repartidor);

        $this->get($vendedor->url())
            ->assertSee('Recogimos sus pedidos el sábado 28 de noviembre a las 15:20. ¡Gracias!')
            ->assertSee('Pedir un recojo');

        // A los 3 días ya no
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->get($vendedor->url())->assertDontSee('Recogimos sus pedidos');
    }

    public function test_la_ruta_tiene_su_limite(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $url = route('vendedor.recojo.pedir', ['enlace' => $vendedor->enlace]);

        for ($i = 0; $i < 10; $i++) {
            $this->post($url, $this->pedido(['paquetes' => '']))->assertRedirect();
        }

        $this->post($url, $this->pedido())->assertStatus(429);
        $this->assertSame(0, Recojo::count());

        // Aparte de los pedidos de su página: esos siguen andando
        $this->post(route('vendedor.pedidos.agregar', ['enlace' => $vendedor->enlace]), ['nombre' => 'María Fernández', 'celular' => '70000001', 'que_es' => 'Caja'])
            ->assertRedirect();
    }

    public function test_sin_el_enlace_no_hay_nada(): void
    {
        $this->post('/v/' . str_repeat('A', 20) . '/recojo', $this->pedido())->assertNotFound();
        $this->post('/v/' . str_repeat('A', 20) . '/recojo/cancelar')->assertNotFound();
        $this->assertSame(0, Recojo::count());
    }

    public function test_el_mapa_muestra_el_recojo_pedido_sin_nadie_asignado(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->post(route('vendedor.recojo.pedir', ['enlace' => $vendedor->enlace]), $this->pedido());

        $this->actingAs($this->admin);
        $datos = null;
        Livewire::test(MapaDomicilios::class)
            ->call('cargar', '2026-11-28', 'sin')
            ->assertReturned(function ($valor) use (&$datos) {
                $datos = $valor;

                return true;
            });

        $parada = collect($datos)->firstWhere('tipo', 'recojo');
        $this->assertNotNull($parada);
        $this->assertSame(['Tienda Sol', null, 'En la tarde · 12 paquetes · Tocar el timbre de arriba', true], [$parada['nombre'], $parada['repartidor'], $parada['nota'], $parada['asignar']]);
    }
}
