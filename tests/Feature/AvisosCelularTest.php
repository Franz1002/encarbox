<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\MiCuenta;
use App\Jobs\AvisarAlCelular;
use App\Models\Package;
use App\Models\SuscripcionAvisos;
use App\Services\Avisos\AvisosCelular;
use App\Services\CobroDomicilio;
use App\Support\Horario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\CelularDePrueba;
use Tests\TestCase;

/**
 * Los avisos al celular de quienes cobran (App\Services\Avisos\AvisosCelular, desde el 19 de noviembre): el cobro a las
 * 23 y a las 24 horas (que además lo vence solo), el comprobante y el domicilio por cobrar; solo a administradores y
 * caja; con la oficina cerrada, al abrir; y activarlos en "Mi cuenta". Lo que llega por WhatsApp está en
 * WebhookWhatsappTest; el protocolo, en WebPushTest.
 */
class AvisosCelularTest extends TestCase
{
    use CelularDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Un martes a media mañana, con la oficina abierta
        Carbon::setTestNow('2026-11-17 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un domicilio que el cliente pidió por WhatsApp y está "Por cobrar". */
    private function pedido(array $columnas = []): Package
    {
        return $this->paquete(['destinatario_nombre' => 'María Fernández'], $columnas + [
            'domicilio' => true,
            'domicilio_estado' => 'solicitado',
            'domicilio_lat' => -17.40,
            'domicilio_lng' => -66.15,
        ]);
    }

    /** El cobro de ese paquete: su referencia (cuándo vence), como la llevan los avisos del cobro. */
    private function cobro(Package $paquete): string
    {
        return (string) Carbon::parse($paquete->fresh()->domicilio_vence_at)->getTimestamp();
    }

    private function avisar(string $tipo, Package $paquete, ?string $referencia = null, bool $alAbrir = false): void
    {
        (new AvisarAlCelular($tipo, $paquete->id, $referencia, now()->toIso8601String(), $alAbrir))->handle();
    }

    public function test_al_cobrar_quedan_los_avisos_de_las_23_y_las_24_horas(): void
    {
        Queue::fake();
        $paquete = $this->pedido();

        CobroDomicilio::cobrar($paquete, 15);

        $vence = Carbon::parse($paquete->fresh()->domicilio_vence_at);
        $this->assertTrue($vence->eq(now()->addHours(24)));
        Queue::assertPushed(AvisarAlCelular::class, 2);
        Queue::assertPushed(AvisarAlCelular::class, fn (AvisarAlCelular $t) => $t->tipo === 'por_vencer'
            && $t->paquete === $paquete->id
            && $t->referencia === (string) $vence->getTimestamp()
            && Carbon::instance($t->delay)->eq($vence->copy()->subHour()));
        Queue::assertPushed(AvisarAlCelular::class, fn (AvisarAlCelular $t) => $t->tipo === 'vencido'
            && Carbon::instance($t->delay)->eq($vence));
    }

    public function test_a_las_23_horas_avisa_a_quienes_cobran_y_al_tocarlo_abre_el_paquete(): void
    {
        [$deAdmin, $celAdmin] = $this->equipo($this->usuario('admin'));
        [$deCaja, $celCaja] = $this->equipo($this->usuario('cajero'));
        // Al repartidor y a una cuenta desactivada no les llega, aunque los hayan activado antes
        $this->equipo($this->usuario('repartidor'));
        $this->equipo($this->usuario('cajero', ['activo' => false]));
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);

        $paquete = $this->pedido();
        CobroDomicilio::cobrar($paquete, 15);
        // La cola de las pruebas no espera: los avisos del cobro corrieron recién, y no les tocaba
        Http::assertNothingSent();

        Carbon::setTestNow('2026-11-18 09:00:00');
        $this->avisar('por_vencer', $paquete, $this->cobro($paquete));

        $recibidos = $this->avisosRecibidos([$deAdmin->endpoint => $celAdmin, $deCaja->endpoint => $celCaja]);
        $this->assertCount(2, $recibidos);
        $this->assertSame([
            'titulo' => 'Cobro por vencer',
            'cuerpo' => "María F. ({$paquete->codigo}) lleva 23 horas sin pagar los Bs 18: el cobro vence a las 10:00.",
            'url' => '/admin/mapa-domicilios?paquete=' . $paquete->id,
            'etiqueta' => 'paquete-' . $paquete->id,
        ], $recibidos[$deCaja->endpoint]);
        $this->assertNotNull($deCaja->fresh()->enviado_at);
    }

    public function test_a_las_24_horas_el_cobro_vence_solo_aunque_nadie_tenga_avisos(): void
    {
        $paquete = $this->pedido();
        CobroDomicilio::cobrar($paquete, 15);

        Carbon::setTestNow('2026-11-18 10:00:00');
        $this->avisar('vencido', $paquete, $this->cobro($paquete));

        $this->assertSame('vencido', $paquete->fresh()->domicilio_estado);
    }

    public function test_el_aviso_de_vencido(): void
    {
        [$equipo, $celular] = $this->equipo($this->usuario('cajero'));
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
        $paquete = $this->pedido();
        CobroDomicilio::cobrar($paquete, 15);

        Carbon::setTestNow('2026-11-18 10:00:30');
        $this->avisar('vencido', $paquete, $this->cobro($paquete));

        $aviso = $this->avisosRecibidos([$equipo->endpoint => $celular])[$equipo->endpoint];
        $this->assertSame('Cobro vencido', $aviso['titulo']);
        $this->assertSame("María F. ({$paquete->codigo}) no pagó los Bs 18 en 24 horas. Vuelve a cobrarle o quita el domicilio en el Mapa de domicilios.", $aviso['cuerpo']);
    }

    public function test_si_ya_no_hace_falta_no_avisa(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $this->equipo(auth()->user());
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);

        // Pagó y se confirmó
        $pagado = $this->pedido();
        CobroDomicilio::cobrar($pagado, 15);
        $cobroPagado = $this->cobro($pagado);
        CobroDomicilio::confirmarPago($pagado->fresh(), now()->addDay());

        // Mandó su comprobante (eso tiene su propio aviso)
        $conComprobante = $this->pedido();
        CobroDomicilio::cobrar($conComprobante, 15);
        $cobroComprobante = $this->cobro($conComprobante);
        $conComprobante->forceFill(['domicilio_comprobante_at' => now()])->save();

        // Se le volvió a cobrar: el aviso del cobro de antes ya no vale
        $recobrado = $this->pedido();
        CobroDomicilio::cobrar($recobrado, 15);
        $cobroViejo = $this->cobro($recobrado);
        Carbon::setTestNow('2026-11-17 12:00:00');
        CobroDomicilio::cobrar($recobrado->fresh(), 20);

        // Se quitó el domicilio
        $quitado = $this->pedido();
        CobroDomicilio::cobrar($quitado, 15);
        $cobroQuitado = $this->cobro($quitado);
        CobroDomicilio::quitar($quitado->fresh());

        // A las 23 horas de esos cobros: sin pagar, los tres avisarían
        Carbon::setTestNow('2026-11-18 09:30:00');
        $this->avisar('por_vencer', $pagado, $cobroPagado);
        $this->avisar('por_vencer', $conComprobante, $cobroComprobante);
        $this->avisar('por_vencer', $quitado, $cobroQuitado);
        // El cobro nuevo todavía no lleva 23 horas (la cola de las pruebas no espera)
        $this->avisar('por_vencer', $recobrado, $this->cobro($recobrado));

        Http::assertNothingSent();
        $this->assertSame('programado', $pagado->fresh()->domicilio_estado);

        // A las 23 horas del cobro nuevo: su aviso sí; el del cobro de antes, no (saldría repetido)
        Carbon::setTestNow('2026-11-18 11:30:00');
        $this->avisar('por_vencer', $recobrado, $cobroViejo);
        Http::assertNothingSent();
        $this->avisar('por_vencer', $recobrado, $this->cobro($recobrado));
        Http::assertSentCount(1);
    }

    public function test_con_la_oficina_cerrada_llega_al_abrir_diciendo_cuando_paso(): void
    {
        [$equipo, $celular] = $this->equipo($this->usuario('admin'));
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
        $paquete = $this->pedido();
        CobroDomicilio::cobrar($paquete, 15);
        $paquete->forceFill(['domicilio_comprobante_at' => now()])->save();
        $comprobante = (string) Carbon::parse($paquete->fresh()->domicilio_comprobante_at)->getTimestamp();

        // El sábado a las 18:30 ya cerró: el aviso vuelve a la cola para la apertura, el domingo a las 9:00 (desde el
        // 28 de noviembre se abre los domingos)
        Carbon::setTestNow('2026-11-21 18:30:00');
        Queue::fake();
        $this->avisar('comprobante', $paquete, $comprobante);

        Http::assertNothingSent();
        Queue::assertPushed(AvisarAlCelular::class, fn (AvisarAlCelular $t) => $t->tipo === 'comprobante'
            && $t->alAbrir
            && $t->ocurrio === '2026-11-21T18:30:00-04:00'
            && Carbon::instance($t->delay)->eq(Carbon::parse('2026-11-22 09:00:00')));

        // El domingo a las 9:00, si todavía hace falta, llega con cuándo pasó
        $trabajo = Queue::pushed(AvisarAlCelular::class)->first();
        Carbon::setTestNow('2026-11-22 09:00:20');
        $trabajo->handle();

        $aviso = $this->avisosRecibidos([$equipo->endpoint => $celular])[$equipo->endpoint];
        $this->assertSame('Llegó un comprobante', $aviso['titulo']);
        $this->assertSame("Ayer a las 18:30, María F. ({$paquete->codigo}) mandó su comprobante de Bs 18. Mira el banco y confirma el pago en el Mapa de domicilios.", $aviso['cuerpo']);
    }

    public function test_si_se_resolvio_de_noche_al_abrir_no_llega(): void
    {
        $this->equipo($this->usuario('admin'));
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
        $paquete = $this->pedido();

        Carbon::setTestNow('2026-11-17 22:10:00');
        Queue::fake();
        $this->avisar('pedido', $paquete);
        $trabajo = Queue::pushed(AvisarAlCelular::class)->first();
        $this->assertTrue(Carbon::instance($trabajo->delay)->eq(Carbon::parse('2026-11-18 09:00:00')));

        // Franz le cobró desde su casa antes de abrir
        CobroDomicilio::cobrar($paquete->fresh(), 15);

        Carbon::setTestNow('2026-11-18 09:00:10');
        $trabajo->handle();
        Http::assertNothingSent();
    }

    public function test_el_horario_de_atencion(): void
    {
        // Desde el 28 de noviembre: lunes a viernes de 9:00 a 19:00, sábados de 9:00 a 17:00 y domingos de 9:00 a 14:00
        // (config('encarbox.sitio.horarios')). El 17 de noviembre de 2026 es martes; el 21, sábado; el 22, domingo
        $this->assertTrue(Horario::abierto(Carbon::parse('2026-11-17 09:00:00')));
        $this->assertTrue(Horario::abierto(Carbon::parse('2026-11-17 18:59:59')));
        $this->assertFalse(Horario::abierto(Carbon::parse('2026-11-17 08:59:59')));
        $this->assertFalse(Horario::abierto(Carbon::parse('2026-11-17 19:00:00')));
        $this->assertTrue(Horario::abierto(Carbon::parse('2026-11-21 09:00:00')));
        $this->assertFalse(Horario::abierto(Carbon::parse('2026-11-21 08:30:00')));
        $this->assertFalse(Horario::abierto(Carbon::parse('2026-11-21 17:00:00')));
        $this->assertTrue(Horario::abierto(Carbon::parse('2026-11-22 10:00:00')));
        $this->assertFalse(Horario::abierto(Carbon::parse('2026-11-22 14:00:00')));

        $apertura = fn (string $desde): string => Horario::apertura(Carbon::parse($desde))->format('Y-m-d H:i');
        $this->assertSame('2026-11-17 10:00', $apertura('2026-11-17 10:00:00'));
        $this->assertSame('2026-11-17 09:00', $apertura('2026-11-17 06:15:00'));
        $this->assertSame('2026-11-18 09:00', $apertura('2026-11-17 19:00:00'));
        $this->assertSame('2026-11-21 09:00', $apertura('2026-11-20 23:30:00'));
        $this->assertSame('2026-11-22 09:00', $apertura('2026-11-21 17:00:00'));
        $this->assertSame('2026-11-23 09:00', $apertura('2026-11-22 14:00:00'));
    }

    public function test_un_equipo_que_ya_no_recibe_se_quita_y_un_error_queda_anotado(): void
    {
        $caja = $this->usuario('cajero');
        [$gone] = $this->equipo($caja, 'https://fcm.googleapis.com/fcm/send/ya-no');
        [$falla] = $this->equipo($caja, 'https://fcm.googleapis.com/fcm/send/falla');
        [$bien, $celular] = $this->equipo($caja, 'https://fcm.googleapis.com/fcm/send/bien');
        Http::fake([
            'fcm.googleapis.com/fcm/send/ya-no' => Http::response('', 410),
            'fcm.googleapis.com/fcm/send/falla' => Http::response('Internal error', 500),
            'fcm.googleapis.com/fcm/send/bien' => Http::response('', 201),
        ]);

        $this->avisar('pedido', $this->pedido());

        $this->assertNull(SuscripcionAvisos::find($gone->id));
        $falla->refresh();
        $this->assertSame(1, $falla->fallos);
        $this->assertSame('El servicio de avisos respondió 500: Internal error', $falla->error);
        $this->assertNotNull($bien->fresh()->enviado_at);
        $this->assertNull($bien->fresh()->error);
    }

    public function test_el_aviso_de_un_domicilio_por_cobrar(): void
    {
        [$equipo, $celular] = $this->equipo($this->usuario('admin'));
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
        $paquete = $this->pedido();

        $this->avisar('pedido', $paquete);
        $this->avisar('otra_vez', $paquete);

        $avisos = collect(Http::recorded())->map(fn ($r) => json_decode($this->descifrar($r[0]->body(), $celular['privada'], $celular['auth']), true));
        $this->assertSame(['Domicilio por cobrar', 'Domicilio por cobrar'], $avisos->pluck('titulo')->all());
        $this->assertSame([
            "María F. ({$paquete->codigo}) pidió la entrega a domicilio y ya mandó su ubicación. Cóbrale desde el Mapa de domicilios.",
            "María F. ({$paquete->codigo}) volvió a pedir la entrega a domicilio. Envíale un cobro nuevo desde el Mapa de domicilios.",
        ], $avisos->pluck('cuerpo')->all());

        // Ya cobrado, el aviso que llega tarde no sale
        CobroDomicilio::cobrar($paquete->fresh(), 15);
        $this->avisar('pedido', $paquete->fresh());
        Http::assertSentCount(2);
    }

    // ── Activarlos (las rutas que usa public/js/avisos-celular.js) ──────────────────────────────────

    private function suscripcion(array $celular, string $endpoint = 'https://fcm.googleapis.com/fcm/send/abc'): array
    {
        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => $celular['p256dh'], 'auth' => $celular['auth']]];
    }

    public function test_el_repartidor_no_los_activa(): void
    {
        $this->actingAs($this->usuario('repartidor'))
            ->postJson(route('filament.admin.avisos.guardar'), $this->suscripcion($this->celular()))
            ->assertForbidden();

        $this->assertSame(0, SuscripcionAvisos::count());
    }

    public function test_activar_ponerlo_al_dia_y_quitarlo(): void
    {
        $caja = $this->usuario('cajero');
        $datos = $this->suscripcion($this->celular());

        $this->actingAs($caja)->postJson(route('filament.admin.avisos.guardar'), $datos, ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/130.0 Mobile Safari/537.36'])->assertOk();
        // Ponerlo al día (la página lo hace una vez por día) no lo repite
        $this->actingAs($caja)->postJson(route('filament.admin.avisos.guardar'), $datos)->assertOk();

        $equipo = SuscripcionAvisos::sole();
        $this->assertSame($caja->id, $equipo->user_id);
        $this->assertSame($datos['endpoint'], $equipo->endpoint);

        // El mismo navegador, con otra persona que cobra: los avisos le llegan a quien lo usa ahora
        $admin = $this->usuario('admin');
        $this->actingAs($admin)->postJson(route('filament.admin.avisos.guardar'), $datos)->assertOk();
        $this->assertSame($admin->id, SuscripcionAvisos::sole()->user_id);

        $this->actingAs($admin)->postJson(route('filament.admin.avisos.quitar'), ['endpoint' => $datos['endpoint']])->assertOk();
        $this->assertSame(0, SuscripcionAvisos::count());
    }

    public function test_solo_se_aceptan_servicios_de_avisos_y_claves_de_verdad(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $celular = $this->celular();

        $this->postJson(route('filament.admin.avisos.guardar'), $this->suscripcion($celular, 'https://ejemplo.com/avisos'))->assertStatus(422);
        $this->postJson(route('filament.admin.avisos.guardar'), $this->suscripcion($celular, 'http://127.0.0.1:3306/'))->assertStatus(422);
        $this->postJson(route('filament.admin.avisos.guardar'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'keys' => ['p256dh' => 'abc', 'auth' => $celular['auth']]])->assertStatus(422);
        $this->postJson(route('filament.admin.avisos.guardar'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc'])->assertStatus(422);

        $this->assertSame(0, SuscripcionAvisos::count());
    }

    public function test_como_mucho_diez_equipos_por_persona(): void
    {
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);

        for ($i = 1; $i <= AvisosCelular::MAXIMO_EQUIPOS + 1; $i++) {
            Carbon::setTestNow(now()->addMinute());
            $this->postJson(route('filament.admin.avisos.guardar'), $this->suscripcion($this->celular(), 'https://fcm.googleapis.com/fcm/send/' . $i))->assertOk();
        }

        $this->assertSame(AvisosCelular::MAXIMO_EQUIPOS, SuscripcionAvisos::count());
        // Se quitó el que hace más que no se ponía al día: el primero
        $this->assertFalse(SuscripcionAvisos::where('huella', SuscripcionAvisos::huellaDe('https://fcm.googleapis.com/fcm/send/1'))->exists());
    }

    public function test_el_aviso_de_prueba_va_solo_a_un_equipo_propio(): void
    {
        $caja = $this->usuario('cajero');
        [$equipo, $celular] = $this->equipo($caja);
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);

        // De noche también: lo pidió la persona
        Carbon::setTestNow('2026-11-17 23:00:00');
        $this->actingAs($caja)->postJson(route('filament.admin.avisos.probar'), ['endpoint' => $equipo->endpoint])
            ->assertOk()
            ->assertJson(['ok' => true, 'error' => null, 'quitado' => false]);

        $aviso = $this->avisosRecibidos([$equipo->endpoint => $celular])[$equipo->endpoint];
        $this->assertSame('Avisos de Encarbox', $aviso['titulo']);
        $this->assertSame('/admin/mi-cuenta', $aviso['url']);

        // El equipo de otra persona, no
        $this->actingAs($this->usuario('admin'))->postJson(route('filament.admin.avisos.probar'), ['endpoint' => $equipo->endpoint])
            ->assertOk()
            ->assertJson(['ok' => false]);
        Http::assertSentCount(1);
    }

    public function test_si_el_servicio_ya_no_reconoce_el_navegador_la_prueba_lo_dice(): void
    {
        $caja = $this->usuario('cajero');
        [$equipo] = $this->equipo($caja);
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 404)]);

        $this->actingAs($caja)->postJson(route('filament.admin.avisos.probar'), ['endpoint' => $equipo->endpoint])
            ->assertOk()
            ->assertJson(['ok' => false, 'quitado' => true]);

        // Ya no está anotado: la página lo apaga y ofrece activarlo de nuevo
        $this->assertNull(SuscripcionAvisos::find($equipo->id));
    }

    // ── "Mi cuenta" ──────────────────────────────────────────────────────────────────────────────────

    public function test_mi_cuenta_los_ofrece_a_quienes_cobran(): void
    {
        $caja = $this->usuario('cajero');
        $this->equipo($caja);
        $this->actingAs($caja);

        Livewire::test(MiCuenta::class)
            ->assertSee('Activar avisos en')
            ->assertSee('Tienes los avisos en 1 equipo')
            ->assertSee('Chrome en Android');

        $this->get(route('filament.admin.auth.profile'))
            ->assertOk()
            ->assertSee('window.EncarboxAvisos.iniciar(', false)
            ->assertSee('js/avisos-celular.js', false);
    }

    public function test_al_repartidor_no_le_aparecen(): void
    {
        $this->actingAs($this->usuario('repartidor'));

        Livewire::test(MiCuenta::class)->assertDontSee('Activar avisos en');

        $this->get(route('filament.admin.auth.profile'))
            ->assertOk()
            ->assertDontSee('window.EncarboxAvisos.iniciar(', false);
    }

    public function test_quitar_un_equipo_desde_mi_cuenta_solo_los_propios(): void
    {
        $caja = $this->usuario('cajero');
        [$propio] = $this->equipo($caja);
        [$ajeno] = $this->equipo($this->usuario('admin'));
        $this->actingAs($caja);

        Livewire::test(MiCuenta::class)
            ->call('quitarEquipo', $ajeno->id)
            ->call('quitarEquipo', $propio->id)
            ->assertNotified('Listo: ese equipo ya no recibe avisos.');

        $this->assertNull(SuscripcionAvisos::find($propio->id));
        $this->assertNotNull(SuscripcionAvisos::find($ajeno->id));
    }
}
