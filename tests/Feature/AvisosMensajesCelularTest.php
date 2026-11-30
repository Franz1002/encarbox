<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\MiCuenta;
use App\Jobs\AvisarMensajeAlCelular;
use App\Services\Avisos\AvisosCelular;
use App\Services\WhatsApp\Conversaciones;
use App\Support\PreferenciasAvisos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Concerns\CelularDePrueba;
use Tests\TestCase;

/**
 * Los mensajes de clientes al celular (30 de noviembre, a pedido de Franz, después de un mensaje que quedó sin
 * responder): lo que un cliente escribe al WhatsApp del sistema y el sistema no atiende solo avisa también en el
 * celular de administradores y caja, no solo en la campana. Uno por conversación, el último con la cuenta; si alguien
 * ya la leyó, nada; de noche, al abrir; y cada uno lo apaga en «Mi cuenta». El protocolo está en WebPushTest.
 */
class AvisosMensajesCelularTest extends TestCase
{
    use CelularDePrueba;
    use RefreshDatabase;

    private const SECRETO = 'secreto-de-prueba';

    private const CLIENTE = '59170000001';

    private int $mensajes = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Un martes a media mañana, con la oficina abierta
        Carbon::setTestNow('2026-11-17 10:00:00');

        config([
            'encarbox.whatsapp_api_enabled' => true,
            'services.whatsapp.token' => 'token-de-prueba',
            'services.whatsapp.phone_number_id' => '100000000000001',
            'services.whatsapp.app_secret' => self::SECRETO,
        ]);

        $enviados = 0;
        Http::fake([
            'graph.facebook.com/*' => function () use (&$enviados) {
                return Http::response(['messages' => [['id' => 'wamid.salida.' . (++$enviados)]]]);
            },
            'fcm.googleapis.com/*' => Http::response('', 201),
        ]);

        // Así se llama en el sistema: su paquete (Conversaciones::contacto)
        $this->paquete(['destinatario_nombre' => 'Dayana Quispe', 'destinatario_telefono' => '+' . self::CLIENTE]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Lo que Meta manda al webhook, firmado con la clave secreta de la app. */
    private function llega(array $mensaje): TestResponse
    {
        $mensaje += ['from' => self::CLIENTE, 'id' => 'wamid.entrada.' . (++$this->mensajes), 'timestamp' => (string) time()];

        $cuerpo = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '200000000000002',
                'changes' => [[
                    'field' => 'messages',
                    'value' => ['messaging_product' => 'whatsapp', 'messages' => [$mensaje]],
                ]],
            ]],
        ]);

        return $this->call('POST', '/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $cuerpo, self::SECRETO),
        ], $cuerpo);
    }

    private function texto(string $texto): TestResponse
    {
        return $this->llega(['type' => 'text', 'text' => ['body' => $texto]]);
    }

    /**
     * Los avisos que llegaron a cada celular de la prueba, ya descifrados. Como avisosRecibidos, pero mirando solo los
     * servicios de avisos: el sistema también le responde al cliente por Meta (la respuesta automática).
     */
    private function recibidos(array $celulares): array
    {
        $leidos = [];

        foreach (Http::recorded() as [$pedido]) {
            if (! str_contains($pedido->url(), 'fcm.googleapis.com')) {
                continue;
            }

            $celular = $celulares[$pedido->url()] ?? null;
            $this->assertNotNull($celular, 'Salió un aviso a un equipo que no es de la prueba: ' . $pedido->url());
            $leidos[$pedido->url()] = json_decode($this->descifrar($pedido->body(), $celular['privada'], $celular['auth']), true);
        }

        return $leidos;
    }

    /** ¿Salió algún aviso al celular? */
    private function salioAlgunAviso(): bool
    {
        return collect(Http::recorded())->contains(fn (array $par): bool => str_contains($par[0]->url(), 'fcm.googleapis.com'));
    }

    private function urlDelChat(): string
    {
        return route('filament.admin.pages.whatsapp.conversaciones', ['tel' => self::CLIENTE], false);
    }

    public function test_un_mensaje_avisa_a_quienes_cobran_y_al_tocarlo_abre_su_chat(): void
    {
        [$deCaja, $celCaja] = $this->equipo($this->usuario('cajero'));
        [$deAdmin, $celAdmin] = $this->equipo($this->usuario('admin'));
        // Al repartidor no le llega, aunque los haya activado antes
        $this->equipo($this->usuario('repartidor'));

        $this->texto('Hola, ¿a qué hora abren el sábado?')->assertOk();

        $recibidos = $this->recibidos([$deCaja->endpoint => $celCaja, $deAdmin->endpoint => $celAdmin]);
        $this->assertCount(2, $recibidos);
        $this->assertSame([
            'titulo' => 'Mensaje de Dayana Q.',
            'cuerpo' => '«Hola, ¿a qué hora abren el sábado?»',
            'url' => $this->urlDelChat(),
            'etiqueta' => 'mensaje-' . self::CLIENTE,
        ], $recibidos[$deCaja->endpoint]);
        // Solo esos dos: al repartidor no salió nada
        $this->assertSame(2, collect(Http::recorded())->filter(fn (array $par): bool => str_contains($par[0]->url(), 'fcm.googleapis.com'))->count());
    }

    public function test_varios_mensajes_seguidos_son_un_solo_aviso_con_la_cuenta(): void
    {
        [$deCaja, $celCaja] = $this->equipo($this->usuario('cajero'));
        // Como en el hosting: los trabajos esperan en la cola y corren juntos, en el minuto siguiente
        Queue::fake([AvisarMensajeAlCelular::class]);

        $this->texto('Hola');
        $this->texto('Buenas tardes');
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg']]);

        Queue::assertPushed(AvisarMensajeAlCelular::class, 3);

        foreach (Queue::pushed(AvisarMensajeAlCelular::class) as $trabajo) {
            $trabajo->handle();
        }

        $recibidos = $this->recibidos([$deCaja->endpoint => $celCaja]);
        $this->assertCount(1, $recibidos);
        $this->assertSame('3 mensajes. El último: Mandó una foto.', $recibidos[$deCaja->endpoint]['cuerpo']);
    }

    public function test_si_alguien_ya_leyo_la_conversacion_no_avisa(): void
    {
        $this->equipo($this->usuario('cajero'));
        Queue::fake([AvisarMensajeAlCelular::class]);

        $this->texto('Hola, ¿tienen mi paquete?');
        // Alguien la abrió en Conversaciones antes de que corriera el trabajo
        Conversaciones::marcarVista(self::CLIENTE);

        foreach (Queue::pushed(AvisarMensajeAlCelular::class) as $trabajo) {
            $trabajo->handle();
        }

        $this->assertFalse($this->salioAlgunAviso());
    }

    public function test_con_la_oficina_cerrada_llega_al_abrir_y_dice_cuando_escribio(): void
    {
        [$deCaja, $celCaja] = $this->equipo($this->usuario('cajero'));
        // Un martes a las 22:14: la oficina cerró a las 19:00 y abre el miércoles a las 9:00
        Carbon::setTestNow('2026-11-17 22:14:00');
        Queue::fake([AvisarMensajeAlCelular::class]);

        $this->texto('¿Mañana abren?');
        Queue::pushed(AvisarMensajeAlCelular::class)->first()->handle();

        $this->assertFalse($this->salioAlgunAviso());
        Queue::assertPushed(AvisarMensajeAlCelular::class, fn (AvisarMensajeAlCelular $t): bool => $t->alAbrir
            && Carbon::instance($t->delay)->eq(Carbon::parse('2026-11-18 09:00:00')));

        Carbon::setTestNow('2026-11-18 09:00:00');
        Queue::pushed(AvisarMensajeAlCelular::class, fn (AvisarMensajeAlCelular $t): bool => $t->alAbrir)->first()->handle();

        $recibidos = $this->recibidos([$deCaja->endpoint => $celCaja]);
        $this->assertSame('Ayer a las 22:14: «¿Mañana abren?»', $recibidos[$deCaja->endpoint]['cuerpo']);
    }

    public function test_quien_lo_apago_en_mi_cuenta_no_lo_recibe(): void
    {
        $caja = $this->usuario('cajero');
        [$deCaja] = $this->equipo($caja);
        [$deAdmin, $celAdmin] = $this->equipo($this->usuario('admin'));
        PreferenciasAvisos::guardar($caja, ['celular' => ['mensajes' => false]]);

        $this->texto('Hola');

        $this->assertSame([$deAdmin->endpoint], array_keys($this->recibidos([$deAdmin->endpoint => $celAdmin])));
        $this->assertFalse(collect(Http::recorded())->contains(fn (array $par): bool => $par[0]->url() === $deCaja->endpoint));
        // Los de domicilios siguen llegando: es otra casilla
        $this->assertTrue(PreferenciasAvisos::quiere($caja, 'celular', 'comprobante'));
    }

    public function test_los_botones_y_las_reacciones_no_avisan(): void
    {
        $this->equipo($this->usuario('cajero'));
        $paquete = $this->paquete(['destinatario_telefono' => '+' . self::CLIENTE]);

        $this->llega(['type' => 'button', 'button' => ['text' => 'Recoger en oficina', 'payload' => 'OFICINA:' . $paquete->id]]);
        $this->llega(['type' => 'reaction', 'reaction' => ['message_id' => 'wamid.salida.1', 'emoji' => '👍']]);

        $this->assertFalse($this->salioAlgunAviso());
    }

    public function test_en_la_demo_no_sale_nada(): void
    {
        config(['encarbox.demo' => true]);
        Queue::fake([AvisarMensajeAlCelular::class]);

        $this->texto('Hola');

        Queue::assertNotPushed(AvisarMensajeAlCelular::class);
    }

    public function test_mi_cuenta_tiene_la_casilla_del_celular_para_los_mensajes(): void
    {
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);

        Livewire::test(MiCuenta::class)
            ->assertSeeHtml('wire:model.live="preferencias.celular.mensajes"')
            ->set('preferencias.celular.mensajes', false);

        $this->assertFalse(PreferenciasAvisos::quiere($caja->fresh(), 'celular', AvisosCelular::MENSAJE));
        $this->assertTrue(PreferenciasAvisos::quiere($caja->fresh(), 'campana', AvisosCelular::MENSAJE));
    }

    public function test_la_campana_no_suena_dos_veces_en_un_celular_que_ya_recibe_el_aviso(): void
    {
        $caja = $this->usuario('cajero');
        $this->texto('Hola');
        $this->actingAs($caja);

        $nuevo = $this->getJson(route('filament.admin.avisos.campana'))->assertOk()->json('nuevos.0');
        $this->assertSame('mensaje', $nuevo['tipo']);
        $this->assertTrue($nuevo['alCelular']);

        // Si lo apagó en el celular, ahí no le llega: la página sí suena
        PreferenciasAvisos::guardar($caja, ['celular' => ['mensajes' => false]]);
        $this->assertFalse($this->getJson(route('filament.admin.avisos.campana'))->json('nuevos.0.alCelular'));
    }
}
