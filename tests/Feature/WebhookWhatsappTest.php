<?php

namespace Tests\Feature;

use App\Jobs\AvisarAlCelular;
use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Notifications\AvisoPanel;
use App\Services\CobroDomicilio;
use App\Services\SeguimientoPaquete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lo que llega de WhatsApp (Meta): la firma, los botones del aviso y el pedido de domicilio.
 * Meta se simula: lo que el sistema "envía" queda en whatsapp_mensajes como saliente.
 */
class WebhookWhatsappTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETO = 'secreto-de-prueba';

    private const CLIENTE = '59170000001';

    private int $mensajes = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.token' => 'token-de-prueba',
            'services.whatsapp.phone_number_id' => '100000000000001',
            'services.whatsapp.app_secret' => self::SECRETO,
            'services.whatsapp.verify_token' => 'verificar-prueba',
        ]);

        // Cada mensaje que sale recibe su propio número de Meta (wamid), como en la realidad
        $enviados = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$enviados) {
            return Http::response(['messages' => [['id' => 'wamid.salida.' . (++$enviados)]]]);
        }]);
    }

    /** Lo que Meta manda al webhook, firmado con la clave secreta de la app (o con otra). */
    private function llega(array $mensaje, ?string $secreto = self::SECRETO): TestResponse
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

        $servidor = ['CONTENT_TYPE' => 'application/json'];

        if ($secreto !== null) {
            $servidor['HTTP_X_HUB_SIGNATURE_256'] = 'sha256=' . hash_hmac('sha256', $cuerpo, $secreto);
        }

        return $this->call('POST', '/webhook/whatsapp', [], [], [], $servidor, $cuerpo);
    }

    private function boton(string $accion, Package $paquete, array $extra = [], ?string $secreto = self::SECRETO): TestResponse
    {
        return $this->llega($extra + ['type' => 'button', 'button' => ['text' => $accion, 'payload' => $accion . ':' . $paquete->id]], $secreto);
    }

    /** Lo último que el sistema le respondió al cliente. */
    private function respuesta(): ?string
    {
        return WhatsappMensaje::where('direccion', 'saliente')->latest('id')->value('contenido');
    }

    public function test_meta_verifica_el_webhook_solo_con_el_token_correcto(): void
    {
        $this->get('/webhook/whatsapp?hub_mode=subscribe&hub_verify_token=verificar-prueba&hub_challenge=12345')
            ->assertOk()
            ->assertSeeText('12345');

        $this->get('/webhook/whatsapp?hub_mode=subscribe&hub_verify_token=otro&hub_challenge=12345')
            ->assertForbidden();
    }

    public function test_sin_la_firma_correcta_no_se_procesa_nada(): void
    {
        $paquete = $this->paquete();

        // Firmado con otra clave, o sin firma: 401, y ni se guarda ni se toca el paquete
        $this->boton('DOMICILIO', $paquete, [], 'otra-clave')->assertStatus(401);
        $this->boton('DOMICILIO', $paquete, [], null)->assertStatus(401);

        $this->assertSame(0, WhatsappMensaje::count());
        $this->assertNull($paquete->fresh()->domicilio_estado);
    }

    public function test_quiero_domicilio_pide_la_ubicacion_y_despues_la_referencia(): void
    {
        $paquete = $this->paquete();

        $this->boton('DOMICILIO', $paquete)->assertOk();
        $this->assertSame('esperando_ubicacion', $paquete->fresh()->domicilio_estado);

        $this->llega(['type' => 'location', 'location' => ['latitude' => -17.38, 'longitude' => -66.15]])->assertOk();
        $paquete->refresh();
        $this->assertSame('esperando_referencia', $paquete->domicilio_estado);
        $this->assertEqualsWithDelta(-17.38, (float) $paquete->domicilio_lat, 0.0001);
        $this->assertStringContainsString('recibimos su ubicación', $this->respuesta());

        $this->llega(['type' => 'text', 'text' => ['body' => 'Casa azul de dos pisos']])->assertOk();
        $paquete->refresh();
        $this->assertSame('solicitado', $paquete->domicilio_estado);
        $this->assertTrue($paquete->domicilio);
        $this->assertStringContainsString('Casa azul de dos pisos', $paquete->domicilio_direccion);
        $this->assertStringContainsString('registramos su pedido de entrega a domicilio', $this->respuesta());
    }

    public function test_el_pedido_y_el_comprobante_avisan_al_celular_de_quienes_cobran(): void
    {
        // Solo el aviso al celular se queda en la cola (App\Services\Avisos\AvisosCelular): lo demás corre como siempre
        Queue::fake([AvisarAlCelular::class]);
        $paquete = $this->paquete();
        $avisos = fn (string $tipo) => Queue::pushed(AvisarAlCelular::class, fn (AvisarAlCelular $t) => $t->tipo === $tipo && $t->paquete === $paquete->id);

        $this->boton('DOMICILIO', $paquete)->assertOk();
        $this->llega(['type' => 'location', 'location' => ['latitude' => -17.38, 'longitude' => -66.15]])->assertOk();
        Queue::assertNothingPushed();

        // Con la referencia queda pedido: ya se le puede cobrar
        $this->llega(['type' => 'text', 'text' => ['body' => 'Casa azul de dos pisos']])->assertOk();
        $this->assertCount(1, $avisos('pedido'));

        CobroDomicilio::cobrar($paquete->fresh(), 15);

        // El comprobante en dos fotos seguidas: un solo aviso, como la respuesta al cliente
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg']])->assertOk();
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-2', 'mime_type' => 'image/jpeg']])->assertOk();
        $this->assertNotNull($paquete->fresh()->domicilio_comprobante_at);
        $this->assertCount(1, $avisos('comprobante'));
        $this->assertSame(
            (string) Carbon::parse($paquete->fresh()->domicilio_comprobante_at)->getTimestamp(),
            $avisos('comprobante')->first()->referencia,
        );
    }

    public function test_volver_a_pedirlo_despues_de_un_cobro_vencido_avisa_al_celular(): void
    {
        Queue::fake([AvisarAlCelular::class]);
        $paquete = $this->paquete([], [
            'domicilio' => true,
            'domicilio_estado' => 'vencido',
            'domicilio_monto' => 15,
            'domicilio_almacenaje' => 3,
            'domicilio_cobrado_at' => now()->subDays(2),
            'domicilio_vence_at' => now()->subDay(),
        ]);

        $this->boton('DOMICILIO', $paquete)->assertOk();

        $this->assertSame('solicitado', $paquete->fresh()->domicilio_estado);
        Queue::assertPushed(AvisarAlCelular::class, fn (AvisarAlCelular $t) => $t->tipo === 'otra_vez' && $t->paquete === $paquete->id);
    }

    public function test_la_campana_del_panel_avisa_el_pedido_y_los_mensajes_sin_respuesta(): void
    {
        $caja = $this->usuario('cajero');
        $paquete = $this->paquete();
        $campana = fn () => $caja->unreadNotifications()->where('type', AvisoPanel::class)->get();

        // Un mensaje que el sistema no contesta solo: a la campana, para que alguien lo lea
        $this->llega(['type' => 'text', 'text' => ['body' => '¿Hasta qué hora atienden?']])->assertOk();
        $this->assertSame(['«¿Hasta qué hora atienden?»'], $campana()->pluck('data.body')->all());

        // El pedido de domicilio lo atiende el sistema: la referencia avisa como pedido, no como mensaje
        $this->boton('DOMICILIO', $paquete)->assertOk();
        $this->llega(['type' => 'location', 'location' => ['latitude' => -17.38, 'longitude' => -66.15]])->assertOk();
        $this->llega(['type' => 'text', 'text' => ['body' => 'Casa azul de dos pisos']])->assertOk();

        // (llegan en el mismo segundo: sin un orden fijo)
        $this->assertSame(['Domicilio por cobrar', 'Mensaje de Cliente D.'], $campana()->pluck('data.title')->sort()->values()->all());
    }

    public function test_un_paquete_ya_entregado_no_vuelve_a_empezar(): void
    {
        $paquete = $this->paquete(['estado' => 'entregado']);

        $this->boton('DOMICILIO', $paquete)->assertOk();

        $this->assertSame("Su paquete {$paquete->codigo} ya fue entregado.", $this->respuesta());
        $this->assertNull($paquete->fresh()->domicilio_estado);
    }

    public function test_un_domicilio_cobrado_no_se_reinicia(): void
    {
        $paquete = $this->paquete([], [
            'domicilio' => true,
            'domicilio_estado' => 'esperando_pago',
            'domicilio_monto' => 15,
            'domicilio_almacenaje' => 3,
            'domicilio_cobrado_at' => now(),
            'domicilio_vence_at' => now()->addDay(),
        ]);

        $this->boton('DOMICILIO', $paquete)->assertOk();

        $this->assertSame('esperando_pago', $paquete->fresh()->domicilio_estado);
        $this->assertStringContainsString('El costo es Bs 18', $this->respuesta());
    }

    public function test_el_boton_de_un_paquete_ajeno_no_lo_toca(): void
    {
        // El paquete es de otro celular: el botón llega con su número de paquete, pero desde este celular
        $ajeno = $this->paquete(['destinatario_telefono' => '+59170000002']);

        $this->boton('DOMICILIO', $ajeno)->assertOk();

        $this->assertNull($ajeno->fresh()->domicilio_estado);
    }

    public function test_meta_repite_un_aviso_y_se_atiende_una_sola_vez(): void
    {
        $paquete = $this->paquete();

        $this->boton('OFICINA', $paquete, ['id' => 'wamid.repetido'])->assertOk();
        $this->boton('OFICINA', $paquete, ['id' => 'wamid.repetido'])->assertOk();

        $this->assertSame(1, WhatsappMensaje::where('direccion', 'saliente')->count());
    }

    public function test_retiro_en_oficina_responde_con_la_direccion(): void
    {
        $paquete = $this->paquete();

        $this->boton('OFICINA', $paquete)->assertOk();

        $this->assertStringContainsString("Puede retirar su paquete {$paquete->codigo} en nuestra oficina", $this->respuesta());
        $this->assertStringContainsString(config('encarbox.sitio.direccion'), $this->respuesta());
        // Y el seguimiento en la web, desde el 18 de noviembre
        $this->assertStringContainsString('Puede ver su paquete aquí: ' . SeguimientoPaquete::enlace($paquete), $this->respuesta());
    }

    public function test_quiero_domicilio_con_el_paquete_en_camino_manda_el_seguimiento(): void
    {
        $paquete = $this->paquete([], [
            'domicilio' => true,
            'domicilio_estado' => 'en_ruta',
            'domicilio_pagado_at' => now(),
        ]);

        $this->boton('DOMICILIO', $paquete)->assertOk();

        $this->assertSame('en_ruta', $paquete->fresh()->domicilio_estado);
        $this->assertStringContainsString("Su paquete {$paquete->codigo} ya está en camino.", $this->respuesta());
        $this->assertStringContainsString('Puede ver por dónde va aquí: ' . SeguimientoPaquete::enlace($paquete), $this->respuesta());
    }

    public function test_darse_de_baja(): void
    {
        $paquete = $this->paquete();

        $this->boton('BAJA', $paquete)->assertOk();

        $this->assertTrue(WhatsappBaja::where('telefono', self::CLIENTE)->exists());
        $this->assertStringContainsString('no le enviaremos más avisos', $this->respuesta());
    }
}
