<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Filament\Pages\MapaDomicilios;
use App\Filament\Pages\MiRuta;
use App\Filament\Resources\VendedorResource\Pages\ListVendedores;
use App\Jobs\AvisarAlVendedor;
use App\Models\Acceso;
use App\Models\Package;
use App\Models\Recojo;
use App\Models\SuscripcionVendedor;
use App\Models\Vendedor;
use App\Services\Avisos\AvisosVendedor;
use App\Services\Recojos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\CelularDePrueba;
use Tests\TestCase;

/**
 * Los avisos en el celular del vendedor (App\Services\Avisos\AvisosVendedor, 27 de noviembre, a pedido de Franz):
 * activarlos en su página, elegir cuáles, quitarlos, y los cuatro avisos (recibimos sus paquetes, entregado, no
 * encontramos a su cliente y su recojo confirmado), uno por paquete y al momento.
 */
class AvisosVendedorTest extends TestCase
{
    use CelularDePrueba;
    use RefreshDatabase;

    private Vendedor $vendedor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-27 10:00:00');
        $this->vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ruta(string $nombre = 'vendedor.avisos'): string
    {
        return route($nombre, ['enlace' => $this->vendedor->enlace]);
    }

    private function suscripcion(array $celular, string $endpoint = 'https://fcm.googleapis.com/fcm/send/vendedor', array $extra = []): array
    {
        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => $celular['p256dh'], 'auth' => $celular['auth']]] + $extra;
    }

    /** Un celular del vendedor con los avisos activados (tipos: null, todos). */
    private function celularDelVendedor(?array $tipos = null, string $endpoint = 'https://fcm.googleapis.com/fcm/send/vendedor'): array
    {
        $celular = $this->celular();

        SuscripcionVendedor::create([
            'vendedor_id' => $this->vendedor->id,
            'endpoint' => $endpoint,
            'huella' => AvisosVendedor::huellaDe($endpoint),
            'p256dh' => $celular['p256dh'],
            'auth' => $celular['auth'],
            'equipo' => 'Chrome en Android',
            'tipos' => $tipos,
        ]);

        return [$endpoint => $celular];
    }

    public function test_su_pagina_trae_la_campanita_y_el_aviso_para_activarlos(): void
    {
        $html = (string) $this->get('/v/' . $this->vendedor->enlace)->assertOk()->getContent();

        $this->assertStringContainsString('data-avisos-boton hidden', $html);
        $this->assertStringContainsString('¿Le avisamos en este celular?', $html);
        $this->assertStringContainsString('js/vendedor-avisos.js', $html);
        $this->assertStringContainsString(str_replace('/', '\/', $this->ruta()), $html);
        // Los cuatro avisos para elegir
        foreach (AvisosVendedor::TIPOS as $clave => $tipo) {
            $this->assertStringContainsString('value="' . $clave . '" data-avisos-tipo', $html);
            $this->assertStringContainsString($tipo['titulo'], $html);
        }
    }

    public function test_activarlos_manda_la_bienvenida_y_ponerlo_al_dia_no(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
        $celular = $this->celular();

        $this->postJson($this->ruta(), $this->suscripcion($celular, extra: ['activar' => true]))
            ->assertOk()
            ->assertJson(['ok' => true, 'nuevo' => true, 'tipos' => array_keys(AvisosVendedor::TIPOS)]);

        $equipo = SuscripcionVendedor::sole();
        $this->assertSame($this->vendedor->id, $equipo->vendedor_id);
        $this->assertNull($equipo->tipos);

        // Al celular le llegó la bienvenida, que se lee como la manda el servidor
        $recibido = $this->avisosRecibidos(['https://fcm.googleapis.com/fcm/send/vendedor' => $celular]);
        $this->assertSame('Avisos de Encarbox', $recibido['https://fcm.googleapis.com/fcm/send/vendedor']['titulo']);
        $this->assertSame('/v/' . $this->vendedor->enlace, $recibido['https://fcm.googleapis.com/fcm/send/vendedor']['url']);

        // La página se pone al día sola al abrirse: sin otro aviso
        $this->postJson($this->ruta(), $this->suscripcion($celular))->assertOk()->assertJson(['nuevo' => false]);
        Http::assertSentCount(1);
    }

    public function test_elige_cuales_quiere_y_los_quita(): void
    {
        $celular = $this->celular();
        $this->postJson($this->ruta(), $this->suscripcion($celular))->assertOk();

        $this->postJson($this->ruta(), $this->suscripcion($celular, extra: ['tipos' => ['recojo', 'entregado']]))
            ->assertOk()
            // En el orden de siempre, no en el que llegaron
            ->assertJson(['tipos' => ['entregado', 'recojo']]);
        $this->assertSame(['entregado', 'recojo'], SuscripcionVendedor::sole()->tipos);

        // Ponerlo al día no cambia lo que eligió
        $this->postJson($this->ruta(), $this->suscripcion($celular))->assertJson(['tipos' => ['entregado', 'recojo']]);

        // Ninguno: sigue anotado, pero no le llega nada
        $this->postJson($this->ruta(), $this->suscripcion($celular, extra: ['tipos' => []]))->assertJson(['tipos' => []]);
        $this->assertSame([], SuscripcionVendedor::sole()->tipos);

        $this->postJson($this->ruta(), $this->suscripcion($celular, extra: ['tipos' => ['borrar_todo']]))->assertStatus(422);

        $this->postJson($this->ruta('vendedor.avisos.quitar'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/vendedor'])->assertOk();
        $this->assertSame(0, SuscripcionVendedor::count());
    }

    public function test_solo_servicios_de_avisos_claves_de_verdad_y_enlaces_que_existen(): void
    {
        $celular = $this->celular();

        $this->postJson($this->ruta(), $this->suscripcion($celular, 'https://ejemplo.com/push'))->assertStatus(422);
        $this->postJson($this->ruta(), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/x', 'keys' => ['p256dh' => 'abc', 'auth' => $celular['auth']]])->assertStatus(422);

        $this->postJson('/v/' . str_repeat('Z', 20) . '/avisos', $this->suscripcion($celular))->assertNotFound();
        $this->assertSame('vendedor_fallido', Acceso::sole()->tipo);
        $this->assertSame(0, SuscripcionVendedor::count());
    }

    public function test_el_personal_con_su_sesion_no_los_activa(): void
    {
        $this->actingAs($this->usuario('admin'));

        $this->postJson($this->ruta(), $this->suscripcion($this->celular()))
            ->assertForbidden()
            ->assertJson(['message' => 'Con tu sesión del panel abierta no se activan los avisos de un vendedor: le llegarían a tu celular. Pruébalo en una ventana de incógnito.']);
        $this->assertSame(0, SuscripcionVendedor::count());
    }

    public function test_como_mucho_cinco_celulares_y_uno_pasa_al_ultimo_vendedor_que_los_activo(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            Carbon::setTestNow(now()->addMinute());
            $this->postJson($this->ruta(), $this->suscripcion($this->celular(), 'https://fcm.googleapis.com/fcm/send/' . $i))->assertOk();
        }

        $this->assertSame(5, SuscripcionVendedor::count());
        $this->assertFalse(SuscripcionVendedor::where('huella', AvisosVendedor::huellaDe('https://fcm.googleapis.com/fcm/send/1'))->exists());

        // El mismo celular en la página de otro vendedor: ahora le avisa de ese
        $otro = Vendedor::anotar('70000098', 'Moda Bella');
        $this->postJson(route('vendedor.avisos', ['enlace' => $otro->enlace]), $this->suscripcion($this->celular(), 'https://fcm.googleapis.com/fcm/send/6'))
            ->assertJson(['nuevo' => true]);
        $this->assertSame($otro->id, SuscripcionVendedor::where('huella', AvisosVendedor::huellaDe('https://fcm.googleapis.com/fcm/send/6'))->sole()->vendedor_id);
    }

    public function test_al_cambiarle_el_enlace_sus_celulares_dejan_de_recibir(): void
    {
        $this->celularDelVendedor();

        $this->vendedor->cambiarEnlace();

        $this->assertSame(0, SuscripcionVendedor::count());
    }

    public function test_recibimos_sus_paquetes_un_aviso_por_recibo(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
        $celulares = $this->celularDelVendedor();
        $uno = $this->paquete(['destinatario_nombre' => 'María Fernández'], ['lote' => 'R-01005']);
        $this->paquete(['destinatario_nombre' => 'Juan Pérez'], ['lote' => 'R-01005']);
        $this->paquete(['destinatario_nombre' => 'Ana Rojas'], ['lote' => 'R-01005']);

        AvisosVendedor::alRegistrar($uno);

        $aviso = $this->avisosRecibidos($celulares)['https://fcm.googleapis.com/fcm/send/vendedor'];
        $this->assertSame('Recibimos sus 3 paquetes', $aviso['titulo']);
        $this->assertSame('Recibo R-01005: sus paquetes para María F., Juan P. y Ana R. ya están en nuestra oficina.', $aviso['cuerpo']);
        $this->assertSame('recibo-R-01005', $aviso['etiqueta']);

        // Con muchos, los dos primeros y cuántos más; con uno, su número de paquete
        for ($i = 0; $i < 3; $i++) {
            $this->paquete(['destinatario_nombre' => 'Cliente ' . $i], ['lote' => 'R-01005']);
        }
        $this->assertSame('Recibo R-01005: sus paquetes para María F., Juan P. y 4 más ya están en nuestra oficina.', AvisosVendedor::mensaje('recibido', $this->vendedor, $uno->id)['datos']['cuerpo']);

        $solo = $this->paquete(['destinatario_nombre' => 'Pedro Gómez'], ['lote' => 'R-01006']);
        $this->assertSame(
            ['Recibimos su paquete', "Su paquete para Pedro G. ({$solo->codigo}) ya está en nuestra oficina."],
            array_values(array_intersect_key(AvisosVendedor::mensaje('recibido', $this->vendedor, $solo->id)['datos'], array_flip(['titulo', 'cuerpo'])))
        );
    }

    public function test_al_registrar_en_la_oficina_sale_el_de_recibido(): void
    {
        Queue::fake([AvisarAlVendedor::class]);
        $this->celularDelVendedor();
        $paquete = $this->paquete([], ['lote' => 'R-01007']);

        // Lo que hace el registro al terminar (CreatePackage::anotarVendedor)
        $metodo = new \ReflectionMethod(\App\Filament\Resources\PackageResource\Pages\CreatePackage::class, 'anotarVendedor');
        $pagina = new \App\Filament\Resources\PackageResource\Pages\CreatePackage();
        $pagina->record = $paquete;
        $metodo->invoke($pagina);

        Queue::assertPushed(AvisarAlVendedor::class, fn (AvisarAlVendedor $aviso) => $aviso->tipo === 'recibido' && $aviso->sujeto === $paquete->id);
    }

    /** Los que viajan a otra sucursal (App\Services\Traslados): va con «Recibimos sus paquetes», y uno con todos. */
    public function test_llegaron_a_la_otra_sucursal(): void
    {
        $quillacollo = \App\Models\Sucursal::query()->where('nombre', 'Quillacollo')->sole();
        $this->assertStringNotContainsString('sucursal', AvisosVendedor::tipos()['recibido']['detalle']);
        $quillacollo->forceFill(['activa' => true])->save();
        \App\Services\Sucursales::olvidarFiltro();
        $this->assertStringContainsString('si van a otra sucursal', AvisosVendedor::tipos()['recibido']['detalle']);

        // Este eligió los suyos antes de que existiera: igual le llega
        $celulares = $this->celularDelVendedor(['recibido']);
        $viaja = fn (string $nombre) => $this->paquete(['destinatario_nombre' => $nombre], ['sucursal_id' => $quillacollo->id, 'sucursal_origen_id' => 1, 'estado' => 'en_camino']);
        [$uno, $dos, $tarde] = [$viaja('María Fernández'), $viaja('Juan Pérez'), $viaja('Ana Rojas')];
        $admin = $this->usuario('admin');
        $this->actingAs($admin);

        // Se escanean de a uno: un solo aviso, unos minutos después
        Queue::fake([AvisarAlVendedor::class]);
        \App\Services\Traslados::recibir([$uno->id], $admin);
        Carbon::setTestNow(now()->addMinute());
        \App\Services\Traslados::recibir([$dos->id], $admin);
        Queue::assertPushed(AvisarAlVendedor::class, 1);
        Queue::assertPushed(AvisarAlVendedor::class, fn (AvisarAlVendedor $a) => $a->tipo === 'llego' && $a->sujeto === $uno->id && $a->delay !== null);

        $datos = AvisosVendedor::mensaje('llego', $this->vendedor, $uno->id)['datos'];
        $this->assertSame(['Llegaron sus 2 paquetes a Quillacollo', 'Sus paquetes para María F. y Juan P. ya están en nuestra oficina de Quillacollo: sus clientes ya pueden recogerlos.'], [$datos['titulo'], $datos['cuerpo']]);

        // Uno que llega más tarde, otro aviso, solo con ese; y si ya se entregó, ninguno
        Carbon::setTestNow(now()->addMinutes(10));
        \App\Services\Traslados::recibir([$tarde->id], $admin);
        Queue::assertPushed(AvisarAlVendedor::class, 2);
        $this->assertSame("Su paquete para Ana R. ({$tarde->codigo}) ya está en nuestra oficina de Quillacollo: su cliente ya puede recogerlo.", AvisosVendedor::mensaje('llego', $this->vendedor, $tarde->id)['datos']['cuerpo']);
        $tarde->fresh()->forceFill(['estado' => 'entregado'])->save();
        $this->assertNull(AvisosVendedor::mensaje('llego', $this->vendedor, $tarde->id));

        // Le llega de verdad a su celular; a quien no quiere «Recibimos», no
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
        (new AvisarAlVendedor('llego', $this->vendedor->id, $uno->id))->handle();
        $this->assertSame('Llegaron sus 2 paquetes a Quillacollo', $this->avisosRecibidos($celulares)['https://fcm.googleapis.com/fcm/send/vendedor']['titulo']);
        SuscripcionVendedor::query()->update(['tipos' => json_encode(['entregado'])]);
        $this->assertSame(0, AvisosVendedor::mandar('llego', $this->vendedor, AvisosVendedor::mensaje('llego', $this->vendedor, $uno->id)));
    }

    public function test_entregado_en_la_oficina(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
        $celulares = $this->celularDelVendedor();
        $paquete = $this->paquete(['destinatario_nombre' => 'María Fernández'], ['created_at' => now()->subDay()]);
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->set('telefonoVerificacion', '70000001')
            ->set('cobroConfirmado', true)
            ->call('confirmarEntrega');

        $this->assertSame('entregado', $paquete->fresh()->estado);
        $aviso = $this->avisosRecibidos($celulares)['https://fcm.googleapis.com/fcm/send/vendedor'];
        $this->assertSame('Paquete entregado', $aviso['titulo']);
        $this->assertSame("Entregamos su paquete para María F. ({$paquete->codigo}) en nuestra oficina.", $aviso['cuerpo']);
        $this->assertSame('paquete-' . $paquete->id, $aviso['etiqueta']);
    }

    public function test_no_encontramos_a_su_cliente(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
        $celulares = $this->celularDelVendedor();
        $juan = $this->usuario('repartidor', ['name' => 'Juan Pérez']);
        $paquete = $this->paquete(['destinatario_nombre' => 'María Fernández'], [
            'domicilio' => true,
            'domicilio_estado' => 'en_ruta',
            'domicilio_pagado_at' => now()->subDay(),
            'domicilio_fecha' => '2026-11-27',
            'domicilio_repartidor_id' => $juan->id,
            'domicilio_repartidor' => $juan->name,
            'domicilio_lat' => -17.39,
            'domicilio_lng' => -66.16,
        ]);
        $this->actingAs($juan);

        Livewire::test(MiRuta::class)->call('noEstaba', $paquete->id)->assertNotified('Marcado: no estaba');

        $aviso = $this->avisosRecibidos($celulares)['https://fcm.googleapis.com/fcm/send/vendedor'];
        $this->assertSame('No encontramos a su cliente', $aviso['titulo']);
        $this->assertSame("Fuimos a entregar su paquete para María F. ({$paquete->codigo}), pero no estaba. El paquete volvió a nuestra oficina: puede avisarle a su cliente.", $aviso['cuerpo']);
    }

    public function test_su_recojo_confirmado_al_elegir_quien_va_y_al_cambiarlo(): void
    {
        Queue::fake([AvisarAlVendedor::class]);
        $this->celularDelVendedor();
        $juan = $this->usuario('repartidor', ['name' => 'Juan Pérez']);
        $pedro = $this->usuario('repartidor', ['name' => 'Pedro Gómez']);
        $caja = $this->usuario('cajero');

        // Lo pide el vendedor desde su página: sin nadie asignado todavía, no hay aviso
        $this->post(route('vendedor.recojo.pedir', ['enlace' => $this->vendedor->enlace]), [
            'fecha' => '2026-11-30',
            'franja' => 'tarde',
            'paquetes' => '12',
            'lat' => '-17.3801234',
            'lng' => '-66.1601234',
            'enlace_mapa' => '',
            'direccion' => 'Av. América casi Pando',
            'nota' => '',
        ])->assertRedirect();
        $recojo = Recojo::sole();
        Queue::assertNotPushed(AvisarAlVendedor::class);

        // La oficina elige quién va
        Recojos::programar($this->vendedor, '2026-11-30', $juan->id, $recojo->nota, $caja);
        Queue::assertPushed(AvisarAlVendedor::class, 1);
        $this->assertSame(
            'Pasamos a recoger sus pedidos el lunes 30 de noviembre, en la tarde. Los recoge Juan.',
            AvisosVendedor::mensaje('recojo', $this->vendedor, $recojo->id)['datos']['cuerpo']
        );
        $this->assertStringEndsWith('#recojo', AvisosVendedor::mensaje('recojo', $this->vendedor, $recojo->id)['datos']['url']);

        // Cambiar solo la nota no avisa; cambiar quién va, desde el mapa, sí
        Recojos::programar($this->vendedor, '2026-11-30', $juan->id, 'Tocar el timbre', $caja);
        Queue::assertPushed(AvisarAlVendedor::class, 1);

        $this->actingAs($caja);
        Livewire::test(MapaDomicilios::class)->call('asignarRecojo', $recojo->id, $pedro->id);
        Queue::assertPushed(AvisarAlVendedor::class, 2);

        // Sin nadie, o cancelado, ya no vale
        Livewire::test(MapaDomicilios::class)->call('asignarRecojo', $recojo->id, null);
        Queue::assertPushed(AvisarAlVendedor::class, 2);
        $this->assertNull(AvisosVendedor::mensaje('recojo', $this->vendedor, $recojo->id));
    }

    public function test_solo_le_llega_lo_que_eligio(): void
    {
        Queue::fake([AvisarAlVendedor::class]);
        $this->celularDelVendedor(['recojo']);
        $paquete = $this->paquete([], ['lote' => 'R-01008']);

        AvisosVendedor::alRegistrar($paquete);
        AvisosVendedor::alEntregar($paquete);
        Queue::assertNothingPushed();

        // Un vendedor sin celulares con avisos: ni siquiera va a la cola
        SuscripcionVendedor::query()->delete();
        AvisosVendedor::alEntregar($paquete);
        Queue::assertNothingPushed();
    }

    public function test_si_ya_no_vale_no_llega_y_un_celular_que_ya_no_recibe_se_quita(): void
    {
        Http::fake([
            'fcm.googleapis.com/fcm/send/ya-no' => Http::response('', 410),
            'fcm.googleapis.com/*' => Http::response('', 201),
        ]);
        $this->celularDelVendedor(null, 'https://fcm.googleapis.com/fcm/send/ya-no');
        $paquete = $this->paquete();

        // Todavía no se entregó: el aviso de entregado no sale
        (new AvisarAlVendedor('entregado', $this->vendedor->id, $paquete->id))->handle();
        Http::assertNothingSent();

        // El paquete de otro remitente no es suyo
        $ajeno = $this->paquete(['remitente_telefono' => '+59170000055'], ['estado' => 'entregado']);
        $this->assertNull(AvisosVendedor::mensaje('entregado', $this->vendedor, $ajeno->id));

        $paquete->forceFill(['estado' => 'entregado'])->save();
        (new AvisarAlVendedor('entregado', $this->vendedor->id, $paquete->id))->handle();
        Http::assertSentCount(1);
        $this->assertSame(0, SuscripcionVendedor::count());
    }

    public function test_en_vendedores_se_ve_quien_recibe_avisos(): void
    {
        $this->celularDelVendedor();
        $this->vendedor->forceFill(['app_abierta_at' => now()])->save();
        $otro = Vendedor::anotar('70000098', 'Moda Bella');
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(ListVendedores::class)
            ->assertSee('Usa la app · la abrió hoy · recibe avisos')
            ->filterTable('con_avisos')
            ->assertCanSeeTableRecords([$this->vendedor])
            ->assertCanNotSeeTableRecords([$otro]);
    }

    public function test_el_service_worker_muestra_el_aviso_y_solo_abre_su_pagina(): void
    {
        $guion = (string) file_get_contents(public_path('sw-vendedor.js'));

        $this->assertStringContainsString("self.addEventListener('push'", $guion);
        $this->assertStringContainsString("!destino.pathname.startsWith('/v/')", $guion);
        // Sigue sin guardar nada
        $this->assertStringNotContainsString('caches.', $guion);
    }

    public function test_en_la_demo_no_hay_avisos_al_vendedor(): void
    {
        config(['encarbox.demo' => true]);
        $this->celularDelVendedor();
        Queue::fake([AvisarAlVendedor::class]);

        AvisosVendedor::alEntregar($this->paquete());
        Queue::assertNothingPushed();

        $this->assertStringNotContainsString('data-avisos-boton', (string) $this->get('/v/' . $this->vendedor->enlace)->getContent());
        $this->postJson($this->ruta(), $this->suscripcion($this->celular()))->assertNotFound();
    }
}
