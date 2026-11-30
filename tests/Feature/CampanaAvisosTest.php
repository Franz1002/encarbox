<?php

namespace Tests\Feature;

use App\Filament\Pages\Conversaciones as PaginaConversaciones;
use App\Jobs\AvisarAlCelular;
use App\Models\Package;
use App\Models\User;
use App\Models\WhatsappMensaje;
use App\Notifications\AvisoPanel;
use App\Services\Avisos\AvisosCelular;
use App\Services\Avisos\AvisosPanel;
use App\Services\CobroDomicilio;
use App\Services\WhatsApp\Conversaciones;
use Filament\Livewire\DatabaseNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * La campana del panel (App\Services\Avisos\AvisosPanel, desde el 20 de noviembre): a quién le llega cada aviso, que
 * lo que alguien ya atendió se apague solo para todos, que el aviso nuevo de un paquete reemplace al anterior, los
 * mensajes de clientes (uno por conversación) y lo que pregunta la página (public/js/campana.js). Lo que llega por
 * WhatsApp hasta la campana está también en WebhookWhatsappTest.
 */
class CampanaAvisosTest extends TestCase
{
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

    private function pedido(array $columnas = []): Package
    {
        return $this->paquete(['destinatario_nombre' => 'María Fernández'], $columnas + [
            'domicilio' => true,
            'domicilio_estado' => 'solicitado',
            'domicilio_lat' => -17.40,
            'domicilio_lng' => -66.15,
        ]);
    }

    /** Los avisos de la campana de esa persona, sin ver. */
    private function campana(User $usuario)
    {
        return $usuario->unreadNotifications()->where('type', AvisoPanel::class)->get();
    }

    /** Un mensaje que escribió un cliente, como lo guarda el webhook. */
    private function mensaje(string $texto, string $telefono = '59170000001', string $tipo = 'text'): WhatsappMensaje
    {
        static $n = 0;

        return WhatsappMensaje::create([
            'wamid' => 'wamid.prueba.' . (++$n),
            'direccion' => 'entrante',
            'telefono' => $telefono,
            'tipo' => $tipo,
            'contenido' => $tipo === 'text' ? $texto : null,
            'estado' => 'recibido',
        ]);
    }

    public function test_un_pedido_de_domicilio_llega_a_la_campana_de_quienes_cobran(): void
    {
        $admin = $this->usuario('admin');
        $caja = $this->usuario('cajero');
        $repartidor = $this->usuario('repartidor');
        $inactivo = $this->usuario('cajero', ['activo' => false]);
        $paquete = $this->pedido();

        AvisosCelular::avisar('pedido', $paquete);

        foreach ([$admin, $caja] as $usuario) {
            $avisos = $this->campana($usuario);
            $this->assertCount(1, $avisos);
            $datos = $avisos->first()->data;
            $this->assertSame('filament', $datos['format']);
            $this->assertSame('Domicilio por cobrar', $datos['title']);
            $this->assertSame("María F. ({$paquete->codigo}) pidió la entrega a domicilio y ya mandó su ubicación.", $datos['body']);
            $this->assertSame('/admin/mapa-domicilios?paquete=' . $paquete->id, $datos['actions'][0]['url']);
            $this->assertTrue($datos['actions'][0]['shouldMarkAsRead']);
            $this->assertSame(['tipo' => 'pedido', 'paquete' => $paquete->id, 'referencia' => null, 'url' => '/admin/mapa-domicilios?paquete=' . $paquete->id], $datos['aviso']);
        }

        $this->assertCount(0, $this->campana($repartidor));
        $this->assertCount(0, $this->campana($inactivo));
    }

    public function test_la_campana_de_filament_lo_muestra(): void
    {
        $caja = $this->usuario('cajero');
        $paquete = $this->pedido();
        AvisosCelular::avisar('pedido', $paquete);

        $this->actingAs($caja);

        Livewire::test(DatabaseNotifications::class)
            ->assertSee('Domicilio por cobrar')
            ->assertSee($paquete->codigo)
            ->assertSee('Ver');
    }

    public function test_lo_que_alguien_ya_atendio_se_apaga_solo_para_todos(): void
    {
        $admin = $this->usuario('admin');
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);

        // Pedido: se apaga al cobrarle
        $pedido = $this->pedido();
        AvisosCelular::avisar('pedido', $pedido);
        $this->assertSame(0, AvisosPanel::apagarResueltos());
        CobroDomicilio::cobrar($pedido->fresh(), 15);

        // Comprobante: se apaga al confirmar el pago
        $conComprobante = $this->pedido();
        CobroDomicilio::cobrar($conComprobante, 15);
        $conComprobante->forceFill(['domicilio_comprobante_at' => now()])->save();
        AvisosCelular::avisar('comprobante', $conComprobante->fresh());

        // Otro comprobante que todavía nadie confirmó: sigue encendido
        $pendiente = $this->pedido();
        CobroDomicilio::cobrar($pendiente, 15);
        $pendiente->forceFill(['domicilio_comprobante_at' => now()])->save();
        AvisosCelular::avisar('comprobante', $pendiente->fresh());

        CobroDomicilio::confirmarPago($conComprobante->fresh(), now()->addDay());

        $this->assertSame(4, AvisosPanel::apagarResueltos());
        foreach ([$admin, $caja] as $usuario) {
            $avisos = $this->campana($usuario);
            $this->assertCount(1, $avisos);
            $this->assertSame($pendiente->id, $avisos->first()->data['aviso']['paquete']);
        }
    }

    public function test_un_paquete_borrado_o_un_domicilio_quitado_tambien_se_apaga(): void
    {
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);
        $quitado = $this->pedido();
        $borrado = $this->pedido();
        AvisosCelular::avisar('pedido', $quitado);
        AvisosCelular::avisar('pedido', $borrado);

        CobroDomicilio::quitar($quitado->fresh());
        $borrado->delete();

        $this->assertSame(2, AvisosPanel::apagarResueltos());
        $this->assertCount(0, $this->campana($caja));
    }

    public function test_el_aviso_nuevo_de_un_paquete_reemplaza_al_anterior(): void
    {
        $caja = $this->usuario('cajero');
        $paquete = $this->pedido();
        CobroDomicilio::cobrar($paquete, 15);
        $cobro = (string) Carbon::parse($paquete->fresh()->domicilio_vence_at)->getTimestamp();

        Carbon::setTestNow('2026-11-18 09:00:00');
        (new AvisarAlCelular('por_vencer', $paquete->id, $cobro, now()->toIso8601String()))->handle();
        $this->assertSame(['Cobro por vencer'], $this->campana($caja)->pluck('data.title')->all());
        $this->assertSame("María F. ({$paquete->codigo}) lleva 23 horas sin pagar los Bs 18: vence a las 10:00.", $this->campana($caja)->first()->data['body']);

        Carbon::setTestNow('2026-11-18 10:00:30');
        (new AvisarAlCelular('vencido', $paquete->id, $cobro, now()->toIso8601String()))->handle();

        $this->assertSame(['Cobro vencido'], $this->campana($caja)->pluck('data.title')->all());
        $this->assertSame(2, $caja->notifications()->count());
    }

    public function test_de_noche_llega_igual_a_la_campana_y_no_se_repite_al_abrir(): void
    {
        $caja = $this->usuario('cajero');
        // Con avisos al celular, para que el trabajo vuelva a la cola para la apertura
        \App\Models\SuscripcionAvisos::create([
            'user_id' => $caja->id,
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc',
            'huella' => \App\Models\SuscripcionAvisos::huellaDe('https://fcm.googleapis.com/fcm/send/abc'),
            'p256dh' => 'x',
            'auth' => 'y',
        ]);

        // Cobro del viernes a las 18:30: a las 23 horas es el sábado a las 17:30, ya cerrado
        Carbon::setTestNow('2026-11-20 18:30:00');
        $paquete = $this->pedido();
        CobroDomicilio::cobrar($paquete, 15);
        $cobro = (string) Carbon::parse($paquete->fresh()->domicilio_vence_at)->getTimestamp();

        Carbon::setTestNow('2026-11-21 17:30:00');
        Queue::fake();
        (new AvisarAlCelular('por_vencer', $paquete->id, $cobro, now()->toIso8601String()))->handle();

        // En la campana ya; al celular, recién al abrir
        $this->assertCount(1, $this->campana($caja));
        $trabajo = Queue::pushed(AvisarAlCelular::class)->first();
        $this->assertTrue($trabajo->alAbrir);

        // Al abrir (el lunes) el trabajo vuelve a correr: no repite el aviso de la campana
        Carbon::setTestNow('2026-11-23 08:00:10');
        try {
            $trabajo->handle();
        } catch (\Throwable) {
            // El celular de prueba no existe: lo que importa aquí es la campana
        }
        $this->assertSame(1, $caja->notifications()->count());
    }

    public function test_un_mensaje_de_un_cliente_va_a_la_campana_uno_por_conversacion(): void
    {
        $admin = $this->usuario('admin');
        $caja = $this->usuario('cajero');
        $this->paquete(['destinatario_nombre' => 'Dayana Quispe', 'destinatario_telefono' => '+59170000001']);

        AvisosPanel::mensaje($this->mensaje('Hola, ¿a qué hora abren?'));

        $aviso = $this->campana($caja)->sole();
        $this->assertSame('Mensaje de Dayana Q.', $aviso->data['title']);
        $this->assertSame('«Hola, ¿a qué hora abren?»', $aviso->data['body']);
        $this->assertSame('/admin/whatsapp/conversaciones?tel=59170000001', $aviso->data['actions'][0]['url']);

        // Otro mensaje de la misma persona: reemplaza al anterior, con la cuenta
        AvisosPanel::mensaje($this->mensaje('foto', '59170000001', 'image'));
        foreach ([$admin, $caja] as $usuario) {
            $avisos = $this->campana($usuario);
            $this->assertCount(1, $avisos);
            $this->assertSame('2 mensajes. El último: Mandó una foto.', $avisos->first()->data['body']);
        }

        // De otra persona (sin paquetes: se ve su número): otro aviso, que va primero
        Carbon::setTestNow(now()->addSeconds(5));
        AvisosPanel::mensaje($this->mensaje('Buenas', '59170000222'));
        $this->assertSame(['Mensaje de 70000222', 'Mensaje de Dayana Q.'], $this->campana($caja)->pluck('data.title')->all());

        // Alguien abre la conversación: se apaga para todos
        $this->assertSame(0, AvisosPanel::apagarResueltos());
        Carbon::setTestNow(now()->addMinute());
        Conversaciones::marcarVista('59170000001');
        $this->assertSame(2, AvisosPanel::apagarResueltos());
        $this->assertSame(['Mensaje de 70000222'], $this->campana($admin)->pluck('data.title')->all());
    }

    public function test_un_aviso_no_se_pierde_si_su_fila_no_avanza(): void
    {
        $caja = $this->usuario('cajero');
        // La espera simulada adelanta el reloj de la prueba: sin eso, con la hora fija, esperaría para siempre
        Sleep::fake(syncWithCarbon: true);

        // Otro aviso de la misma conversación que no termina (o un candado que quedó tomado): a los 3 segundos, igual
        Cache::lock('campana-mensaje-59170000001', 60)->get();
        AvisosPanel::mensaje($this->mensaje('Hola'));
        $this->assertCount(1, $this->campana($caja));

        Cache::lock('campana-paquete-' . ($paquete = $this->pedido())->id, 60)->get();
        AvisosCelular::avisar('pedido', $paquete);
        $this->assertSame(['Domicilio por cobrar', 'Mensaje de 70000001'], $this->campana($caja)->pluck('data.title')->sort()->values()->all());
    }

    public function test_lo_que_escribe_el_cliente_se_ve_tal_cual_nunca_como_un_enlace(): void
    {
        $caja = $this->usuario('cajero');
        AvisosPanel::mensaje($this->mensaje('<a href="https://ejemplo.com/pago">Pague aquí</a> <b>urgente</b>'));

        $this->actingAs($caja);

        // Se ve como texto: "<a href=…>" escrito, sin enlace ni negrita
        Livewire::test(DatabaseNotifications::class)
            ->assertSee('Pague aquí')
            ->assertSeeHtml('«&lt;a href')
            ->assertDontSeeHtml('<a href="https://ejemplo.com/pago"')
            ->assertDontSeeHtml('<b>urgente</b>');
    }

    public function test_la_pagina_pregunta_que_hay_de_nuevo(): void
    {
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);
        $url = route('filament.admin.avisos.campana');

        // El número y lo suyo sin ver de los últimos minutos (la página lleva la cuenta de qué ya sonó y qué ya salió)
        $paquete = $this->pedido();
        AvisosCelular::avisar('pedido', $paquete);
        $primera = $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
        $this->assertSame(1, $primera['sinVer']);
        $this->assertSame(['pedido'], array_column($primera['nuevos'], 'tipo'));

        // Llega un mensaje: sale primero, y desde el 30 de noviembre también va al celular (en un equipo que ya lo
        // recibe así, la página no suena otra vez). El pedido sigue viniendo mientras sea reciente y no se vea: la
        // página no lo repite (ya lo anotó)
        Carbon::setTestNow(now()->addSeconds(20));
        AvisosPanel::mensaje($this->mensaje('¿Ya llegó mi paquete?'));
        $segunda = $this->getJson($url)->assertOk()->json();
        $this->assertSame(2, $segunda['sinVer']);
        $this->assertSame(['mensaje', 'pedido'], array_column($segunda['nuevos'], 'tipo'));
        $this->assertSame($primera['nuevos'][0]['id'], $segunda['nuevos'][1]['id']);
        $this->assertSame('59170000001', $segunda['nuevos'][0]['telefono']);
        $this->assertTrue($segunda['nuevos'][0]['alCelular']);

        // Pasados los minutos de "reciente", ya no suenan ni salen flotando: quedan en la campana, con el número
        Carbon::setTestNow(now()->addMinutes(AvisosPanel::MINUTOS_RECIENTE + 1));
        $tarde = $this->getJson($url)->assertOk()->json();
        $this->assertSame([], $tarde['nuevos']);
        $this->assertSame(2, $tarde['sinVer']);

        // Un comprobante, en el horario: ese sí va también al celular
        CobroDomicilio::cobrar($paquete->fresh(), 15);
        Carbon::setTestNow(now()->addSeconds(20));
        $paquete->forceFill(['domicilio_comprobante_at' => now()])->save();
        AvisosCelular::avisar('comprobante', $paquete->fresh());
        $tercera = $this->getJson($url)->assertOk()->json();
        $this->assertSame(['comprobante'], array_column($tercera['nuevos'], 'tipo'));
        $this->assertTrue($tercera['nuevos'][0]['alCelular']);
        $this->assertSame('/admin/mapa-domicilios?paquete=' . $paquete->id, $tercera['nuevos'][0]['url']);
        // El del pedido se apagó al cobrarle (y lo reemplazó el del comprobante)
        $this->assertSame(2, $tercera['sinVer']);
    }

    public function test_la_campana_no_gasta_los_pedidos_de_la_prueba_de_avisos(): void
    {
        $this->actingAs($this->usuario('cajero'));

        // La campana tiene su propia cuenta: 60 por minuto
        for ($i = 0; $i < 60; $i++) {
            $this->getJson(route('filament.admin.avisos.campana'))->assertOk();
        }
        $this->getJson(route('filament.admin.avisos.campana'))->assertStatus(429);

        // "Enviar un aviso de prueba" y activarlos, la suya: no se gastaron
        $this->postJson(route('filament.admin.avisos.probar'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/no-existe'])->assertOk();
        $this->postJson(route('filament.admin.avisos.quitar'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/no-existe'])->assertOk();
    }

    public function test_conversaciones_da_por_leido_solo_lo_que_alguien_mira(): void
    {
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);
        $this->mensaje('Hola');
        $leido = fn (): bool => ! Conversaciones::tieneSinLeer('59170000001');

        // Abrir la página en la conversación (el "Ver" de la campana) la da por leída
        $pagina = Livewire::withQueryParams(['tel' => '59170000001'])->test(PaginaConversaciones::class);
        $this->assertTrue($leido());

        // Llega otro mensaje, y la página se actualiza sola: si nadie la mira (escondida, o sin usarla), sigue sin leer
        Carbon::setTestNow(now()->addMinute());
        AvisosPanel::mensaje($this->mensaje('¿Me escuchan?'));
        $pagina->call('refrescar', false);
        $this->assertFalse($leido());
        $this->assertSame(0, AvisosPanel::apagarResueltos());
        $this->assertCount(1, $this->campana($caja));

        // Alguien la mira: queda leída, y el aviso de la campana se apaga para todos
        Carbon::setTestNow(now()->addSeconds(10));
        $pagina->call('refrescar', true);
        $this->assertTrue($leido());
        $this->assertSame(1, AvisosPanel::apagarResueltos());

        // Abrirla desde la lista o responder, también
        Carbon::setTestNow(now()->addMinute());
        $this->mensaje('Gracias');
        Livewire::test(PaginaConversaciones::class)->call('abrir', '59170000001');
        $this->assertTrue($leido());

        Carbon::setTestNow(now()->addMinute());
        $this->mensaje('¿Y el paquete?');
        $pagina->set('texto', '')->call('enviar');
        $this->assertTrue($leido());
    }

    public function test_el_repartidor_no_tiene_campana(): void
    {
        $this->actingAs($this->usuario('repartidor'));

        $this->getJson(route('filament.admin.avisos.campana'))->assertForbidden();
        $this->get(route('filament.admin.auth.profile'))
            ->assertOk()
            ->assertDontSee('window.EncarboxCampana.iniciar(', false)
            ->assertDontSee('database-notifications', false);
    }

    public function test_las_paginas_arrancan_la_campana_para_quienes_cobran(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $this->get(route('filament.admin.auth.profile'))
            ->assertOk()
            ->assertSee('window.EncarboxCampana.iniciar(', false)
            ->assertSee('js/campana.js', false)
            ->assertSee('database-notifications', false);
    }

    public function test_los_avisos_viejos_se_borran(): void
    {
        $caja = $this->usuario('cajero');
        AvisosCelular::avisar('pedido', $this->pedido());

        Carbon::setTestNow(now()->addDays(AvisosPanel::DIAS + 1));
        AvisosCelular::avisar('pedido', $this->pedido());

        $this->assertSame(1, AvisosPanel::olvidarViejos());
        $this->assertSame(1, $caja->notifications()->count());
        $this->assertSame(1, DatabaseNotification::count());
    }
}
