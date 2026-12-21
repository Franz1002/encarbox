<?php

namespace Tests\Feature;

use App\Jobs\AvisarAlCelular;
use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Notifications\AvisoPanel;
use App\Services\Avisos\AvisosCelular;
use App\Services\Avisos\AvisosPanel;
use App\Services\CobroDomicilio;
use App\Services\SeguimientoPaquete;
use App\Services\WhatsApp\Conversaciones;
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

    /** Meta rechaza lo que el sistema le manda (por ejemplo, la respuesta al cliente). */
    private bool $metaRechaza = false;

    /** Meta no acepta los mensajes con botón de enlace: sale el texto de siempre (App\Support\EnlacesWhatsapp). */
    private bool $metaRechazaBotones = false;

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
        Http::fake(['graph.facebook.com/*' => function (\Illuminate\Http\Client\Request $pedido) use (&$enviados) {
            if ($this->metaRechazaBotones && ($pedido['interactive']['type'] ?? null) === 'cta_url') {
                return Http::response(['error' => ['message' => '(#131009) Parameter value is not valid']], 400);
            }

            if ($this->metaRechaza) {
                return Http::response(['error' => ['message' => 'Message failed to send because more than 24 hours have passed', 'code' => 131047]], 400);
            }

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
        // El pin de la oficina va después del texto (4 de diciembre): la respuesta es el mensaje de antes
        return WhatsappMensaje::where('direccion', 'saliente')->where('tipo', '!=', 'location')->latest('id')->value('contenido');
    }

    /** El último pedido de la ubicación de WhatsApp (después va el botón «Marcar en el mapa»). */
    private function pedidoDeUbicacion(): ?string
    {
        return WhatsappMensaje::where('direccion', 'saliente')
            ->where('payload->interactive->type', 'location_request_message')->latest('id')->value('contenido');
    }

    /** La dirección del botón «Ver mi paquete» del último mensaje con botón (App\Support\EnlacesWhatsapp). */
    private function botonEnlace(): ?string
    {
        $mensaje = WhatsappMensaje::where('direccion', 'saliente')->where('payload->interactive->type', 'cta_url')->latest('id')->first();

        return $mensaje?->payload['interactive']['action']['parameters']['url'] ?? null;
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

    public function test_un_paquete_devuelto_al_remitente_ya_no_se_retira_ni_se_lleva(): void
    {
        // El comprador canceló y se le devolvió al vendedor (App\Services\DevolucionRemitente): si después toca un botón
        // del aviso, se le dice y nada cambia (antes, «Quiero domicilio» habría empezado un domicilio)
        $paquete = $this->paquete([], ['estado' => 'devuelto', 'devuelto_at' => now()]);

        $this->boton('DOMICILIO', $paquete)->assertOk();
        $this->assertStringContainsString('se le devolvió a quien lo envió', (string) $this->respuesta());
        $this->assertNull($paquete->fresh()->domicilio_estado);

        $this->boton('OFICINA', $paquete)->assertOk();
        $this->assertStringContainsString('ya no está en nuestra oficina', (string) $this->respuesta());
        $this->assertSame('devuelto', $paquete->fresh()->estado);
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
        Carbon::setTestNow(now()->addMinutes(5));
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg']])->assertOk();
        $primera = now()->getTimestamp();
        Carbon::setTestNow(now()->addSeconds(40));
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-2', 'mime_type' => 'image/jpeg']])->assertOk();
        $this->assertNotNull($paquete->fresh()->domicilio_comprobante_at);
        $this->assertCount(1, $avisos('comprobante'));
        $referencia = $avisos('comprobante')->first()->referencia;
        $this->assertSame((string) $primera, $referencia);

        // La segunda foto no le quita el aviso: el trabajo de la cola, que corre después, lo manda igual
        $this->assertTrue(AvisosCelular::sigueValiendo('comprobante', $paquete->fresh(), $referencia));

        // Un cobro nuevo, y su comprobante: ese aviso ya es de otro cobro
        Carbon::setTestNow(now()->addHour());
        CobroDomicilio::cobrar($paquete->fresh(), 15);
        $this->assertFalse(AvisosCelular::sigueValiendo('comprobante', $paquete->fresh(), $referencia));
        Carbon::setTestNow(now()->addMinute());
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-3', 'mime_type' => 'image/jpeg']])->assertOk();
        $this->assertFalse(AvisosCelular::sigueValiendo('comprobante', $paquete->fresh(), $referencia));
        $this->assertCount(2, $avisos('comprobante'));
        Carbon::setTestNow();
    }

    public function test_el_comprobante_en_dos_fotos_sigue_en_la_campana(): void
    {
        $caja = $this->usuario('cajero');
        $paquete = $this->paquete([], [
            'domicilio' => true,
            'domicilio_estado' => 'solicitado',
            'domicilio_lat' => -17.38,
            'domicilio_lng' => -66.15,
        ]);
        CobroDomicilio::cobrar($paquete, 15);
        $campana = fn () => $caja->unreadNotifications()->where('type', AvisoPanel::class)->get()->pluck('data.title')->all();

        Carbon::setTestNow(now()->addMinutes(3));
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg']])->assertOk();
        Carbon::setTestNow(now()->addSeconds(30));
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-2', 'mime_type' => 'image/jpeg']])->assertOk();

        // Lo que apaga lo resuelto no lo toca: el pago sigue por confirmar
        $this->assertSame(0, AvisosPanel::apagarResueltos());
        $this->assertSame(['Llegó un comprobante'], $campana());
        Carbon::setTestNow();
    }

    public function test_si_meta_rechaza_la_respuesta_el_aviso_sale_igual(): void
    {
        $caja = $this->usuario('cajero');
        Queue::fake([AvisarAlCelular::class]);
        $paquete = $this->paquete();
        $campana = fn () => $caja->unreadNotifications()->where('type', AvisoPanel::class)->get()->pluck('data.title')->all();

        $this->boton('DOMICILIO', $paquete)->assertOk();
        $this->llega(['type' => 'location', 'location' => ['latitude' => -17.38, 'longitude' => -66.15]])->assertOk();

        // La referencia: el pedido queda igual, y el aviso sale aunque Meta no deje responderle
        $this->metaRechaza = true;
        $this->llega(['type' => 'text', 'text' => ['body' => 'Casa azul de dos pisos']])->assertOk();
        $this->assertSame('solicitado', $paquete->fresh()->domicilio_estado);
        $this->assertSame(['Domicilio por cobrar'], $campana());
        Queue::assertPushed(AvisarAlCelular::class, fn (AvisarAlCelular $t) => $t->tipo === 'pedido');

        // El comprobante, igual
        $this->metaRechaza = false;
        CobroDomicilio::cobrar($paquete->fresh(), 15);
        $this->metaRechaza = true;
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg']])->assertOk();
        $this->assertNotNull($paquete->fresh()->domicilio_comprobante_at);
        $this->assertSame(['Llegó un comprobante'], $campana());
        Queue::assertPushed(AvisarAlCelular::class, fn (AvisarAlCelular $t) => $t->tipo === 'comprobante');

        // Las respuestas que no salieron quedan anotadas como fallidas, como siempre
        $this->assertSame(2, WhatsappMensaje::where('direccion', 'saliente')->where('estado', 'failed')->count());
    }

    public function test_una_ubicacion_que_nadie_pidio_o_un_contacto_van_a_la_campana(): void
    {
        $caja = $this->usuario('cajero');
        $campana = fn () => $caja->unreadNotifications()->where('type', AvisoPanel::class)->get()->pluck('data.body')->all();

        // Una reacción (un 👍) no pide nada
        $this->llega(['type' => 'reaction', 'reaction' => ['message_id' => 'wamid.salida.1', 'emoji' => '👍']])->assertOk();
        $this->assertSame([], $campana());

        // Una ubicación sin un domicilio que la espere: nadie la atendió, alguien tiene que leerla
        $this->llega(['type' => 'location', 'location' => ['latitude' => -17.38, 'longitude' => -66.15]])->assertOk();
        $this->assertSame(['Mandó una ubicación.'], $campana());
        $this->assertTrue(Conversaciones::tieneSinLeer(self::CLIENTE));
        $this->assertSame(0, AvisosPanel::apagarResueltos());

        // Un contacto: en el mismo aviso de esa conversación
        $this->llega(['type' => 'contacts', 'contacts' => [['name' => ['formatted_name' => 'Ana'], 'phones' => [['phone' => '+59170000002']]]]])->assertOk();
        $this->assertSame(['2 mensajes. El último: Mandó un contacto.'], $campana());

        // La respuesta automática sigue siendo solo para textos, fotos y audios
        $this->assertSame(0, WhatsappMensaje::where('direccion', 'saliente')->count());
    }

    public function test_la_ubicacion_de_un_domicilio_no_queda_sin_leer(): void
    {
        $paquete = $this->paquete();

        $this->boton('DOMICILIO', $paquete)->assertOk();
        $this->llega(['type' => 'location', 'location' => ['latitude' => -17.38, 'longitude' => -66.15]])->assertOk();

        // La atendió el sistema: ni la campana ni el número de Conversaciones
        $this->assertSame('esperando_referencia', $paquete->fresh()->domicilio_estado);
        $this->assertFalse(Conversaciones::tieneSinLeer(self::CLIENTE));
        $this->assertSame(0, Conversaciones::conNovedades());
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

        // Una sola respuesta: el texto y, debajo, el pin de la oficina
        $this->assertSame(2, WhatsappMensaje::where('direccion', 'saliente')->count());
        $this->assertSame(1, WhatsappMensaje::where('direccion', 'saliente')->where('tipo', 'location')->count());
    }

    public function test_retiro_en_oficina_responde_con_la_direccion(): void
    {
        $paquete = $this->paquete();

        $this->boton('OFICINA', $paquete)->assertOk();

        $this->assertStringContainsString("Puede retirar su paquete {$paquete->codigo} en nuestra oficina", $this->respuesta());
        $this->assertStringContainsString(config('encarbox.sitio.direccion'), $this->respuesta());
        // Y el seguimiento en la web, desde el 18 de noviembre; desde el 4 de diciembre en un botón, y la oficina como
        // pin de mapa: escritos en el texto, en el celular del cliente no siempre se podían tocar
        $this->assertStringContainsString('Puede ver su paquete con el botón de abajo.', $this->respuesta());
        $this->assertStringNotContainsString('http', $this->respuesta());
        $this->assertSame(SeguimientoPaquete::enlace($paquete), $this->botonEnlace());

        $pin = WhatsappMensaje::where('direccion', 'saliente')->where('tipo', 'location')->sole();
        $this->assertSame(config('encarbox.oficina.lat'), $pin->payload['location']['latitude']);
        $this->assertSame(config('encarbox.oficina.lng'), $pin->payload['location']['longitude']);
        $this->assertSame('Encarbox', $pin->payload['location']['name']);
    }

    public function test_si_meta_no_acepta_el_boton_sale_el_texto_con_las_direcciones(): void
    {
        $paquete = $this->paquete();
        $this->metaRechazaBotones = true;

        $this->boton('OFICINA', $paquete)->assertOk();

        $this->assertStringContainsString('Puede ver su paquete aquí: ' . SeguimientoPaquete::enlace($paquete), $this->respuesta());
        $this->assertStringContainsString(config('encarbox.sitio.mapa_url'), $this->respuesta());
        $this->assertSame(0, WhatsappMensaje::where('direccion', 'saliente')->where('tipo', 'location')->count());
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
        $this->assertStringContainsString('Puede ver por dónde va con el botón de abajo.', $this->respuesta());
        $this->assertSame(SeguimientoPaquete::enlace($paquete), $this->botonEnlace());
    }

    public function test_darse_de_baja(): void
    {
        $paquete = $this->paquete();

        $this->boton('BAJA', $paquete)->assertOk();

        $this->assertTrue(WhatsappBaja::where('telefono', self::CLIENTE)->exists());
        $this->assertStringContainsString('no le enviaremos más avisos', $this->respuesta());
    }

    /** Un botón de los que manda el sistema: vuelve como mensaje interactivo, con su id. */
    private function toca(string $id, string $titulo = 'Botón'): TestResponse
    {
        return $this->llega(['type' => 'interactive', 'interactive' => [
            'type' => 'button_reply',
            'button_reply' => ['id' => $id, 'title' => $titulo],
        ]]);
    }

    /** Un domicilio que ya se le entregó a este cliente, con la ubicación y la referencia que mandó. */
    private function domicilioAnterior(array $columnas = []): Package
    {
        return $this->paquete([], $columnas + [
            'estado' => 'entregado',
            'domicilio' => true,
            'domicilio_estado' => 'en_ruta',
            'domicilio_lat' => -17.39,
            'domicilio_lng' => -66.16,
            'domicilio_direccion' => 'Referencia del cliente: Casa verde frente al parque',
        ]);
    }

    public function test_quien_ya_tuvo_un_domicilio_elige_la_misma_direccion(): void
    {
        $anterior = $this->domicilioAnterior();
        $paquete = $this->paquete();

        // Desde el 21 de diciembre (como Yango, CotizarDomicilio): «Domicilio» manda el mapa con el precio, que abre en
        // la dirección de la vez pasada con su referencia. Si es ahí, solo confirma
        $this->boton('DOMICILIO', $paquete)->assertOk();
        $enlace = $this->botonEnlace();
        $this->assertStringContainsString('/ubicacion/' . $paquete->codigo, (string) $enlace);
        $this->assertStringContainsString('Ver el costo y pedir', (string) $this->respuesta());
        // Mientras tanto espera su ubicación, por si la manda por WhatsApp igual
        $this->assertSame('esperando_ubicacion', $paquete->fresh()->domicilio_estado);
        $this->get($enlace)->assertOk()->assertSee(['"punto":{"lat":-17.39', 'Casa verde frente al parque'], false);

        // Un «Sí, ahí mismo» de un mensaje de antes sigue sirviendo
        $this->toca('MISMA:' . $paquete->id, 'Sí, ahí mismo')->assertOk();
        $paquete->refresh();
        $this->assertTrue($paquete->domicilio);
        $this->assertSame('solicitado', $paquete->domicilio_estado);
        $this->assertEqualsWithDelta(-17.39, (float) $paquete->domicilio_lat, 0.0001);
        $this->assertEqualsWithDelta(-66.16, (float) $paquete->domicilio_lng, 0.0001);
        $this->assertStringContainsString('Referencia del cliente: Casa verde frente al parque', $paquete->domicilio_direccion);
        $this->assertStringContainsString($anterior->codigo, $paquete->domicilio_direccion);
        $this->assertStringContainsString('en la misma dirección de la vez pasada', (string) $this->respuesta());

        // Tocarlo otra vez no lo rehace
        $this->toca('MISMA:' . $paquete->id)->assertOk();
        $this->assertSame(1, substr_count($paquete->fresh()->domicilio_direccion, 'Referencia del cliente'));
    }

    public function test_otra_direccion_pide_la_ubicacion_como_siempre(): void
    {
        $this->domicilioAnterior();
        $paquete = $this->paquete();

        $this->boton('DOMICILIO', $paquete)->assertOk();
        $this->toca('OTRA:' . $paquete->id, 'Otra dirección')->assertOk();
        $this->assertSame('esperando_ubicacion', $paquete->fresh()->domicilio_estado);
        $this->assertStringContainsString('comparta la ubicación', (string) $this->pedidoDeUbicacion());

        $this->llega(['type' => 'location', 'location' => ['latitude' => -17.41, 'longitude' => -66.17]])->assertOk();
        $this->llega(['type' => 'text', 'text' => ['body' => 'Edificio blanco, piso 3']])->assertOk();
        $paquete->refresh();
        $this->assertSame('solicitado', $paquete->domicilio_estado);
        $this->assertEqualsWithDelta(-17.41, (float) $paquete->domicilio_lat, 0.0001);
        $this->assertStringContainsString('Edificio blanco, piso 3', $paquete->domicilio_direccion);
        $this->assertStringNotContainsString('Casa verde', $paquete->domicilio_direccion);
    }

    public function test_si_manda_su_ubicacion_sin_tocar_un_boton_sigue_como_siempre(): void
    {
        $this->domicilioAnterior();
        $paquete = $this->paquete();

        $this->boton('DOMICILIO', $paquete)->assertOk();
        $this->llega(['type' => 'location', 'location' => ['latitude' => -17.41, 'longitude' => -66.17]])->assertOk();
        $this->assertSame('esperando_referencia', $paquete->fresh()->domicilio_estado);

        // Un «Sí, ahí mismo» tarde no pisa la ubicación que mandó
        $this->toca('MISMA:' . $paquete->id)->assertOk();
        $this->assertEqualsWithDelta(-17.41, (float) $paquete->fresh()->domicilio_lat, 0.0001);
        $this->assertSame('esperando_referencia', $paquete->fresh()->domicilio_estado);
    }

    public function test_sin_un_domicilio_de_los_ultimos_6_meses_se_pide_la_ubicacion(): void
    {
        // Uno de hace 7 meses, y otro de otro cliente: no cuentan
        $this->domicilioAnterior(['created_at' => now()->subMonths(7)]);
        $this->paquete(['destinatario_telefono' => '+59170000002'], [
            'domicilio_lat' => -17.39, 'domicilio_lng' => -66.16, 'domicilio_direccion' => 'Referencia del cliente: Otra casa',
        ]);
        $paquete = $this->paquete();

        // El mapa del precio (21 de diciembre) abre sin un lugar puesto: no hay uno de la vez pasada que sirva
        $this->boton('DOMICILIO', $paquete)->assertOk();
        $this->assertStringContainsString('Ver el costo y pedir', (string) $this->respuesta());
        $this->get($this->botonEnlace())->assertOk()->assertSee('"punto":null', false)->assertDontSee('Otra casa');
    }

    public function test_un_boton_de_otro_cliente_no_cambia_nada(): void
    {
        $this->domicilioAnterior();
        $ajeno = $this->paquete(['destinatario_telefono' => '+59170000002'], ['domicilio_estado' => 'esperando_ubicacion']);

        $this->toca('MISMA:' . $ajeno->id)->assertOk();
        $this->assertSame('esperando_ubicacion', $ajeno->fresh()->domicilio_estado);
        $this->assertNull($ajeno->fresh()->domicilio_lat);
    }

    /**
     * «Pedir mi enlace» (21 de diciembre, a pedido de Franz): una vendedora registrada le escribe al WhatsApp del sistema
     * pidiendo su enlace y el sistema se lo contesta solo, con el botón «Abrir mi página». Como mucho una vez cada 10
     * minutos, y sin pasar por la campana.
     */
    public function test_la_vendedora_que_pide_su_enlace_lo_recibe_al_momento(): void
    {
        Carbon::setTestNow('2026-12-21 10:00:00');
        $caja = $this->usuario('cajero');
        $campana = fn () => $caja->unreadNotifications()->where('type', AvisoPanel::class)->count();
        $vendedor = \App\Models\Vendedor::anotar('70000001', 'Tienda Sol');

        $this->llega(['type' => 'text', 'text' => ['body' => \App\Services\EnlaceVendedor::MENSAJE_PEDIR]])->assertOk();

        $this->assertSame($vendedor->url(), $this->botonEnlace());
        $respuesta = WhatsappMensaje::where('direccion', 'saliente')->latest('id')->first();
        $this->assertSame(self::CLIENTE, $respuesta->telefono);
        $this->assertSame('Abrir mi página', $respuesta->payload['interactive']['action']['parameters']['display_text']);
        $this->assertStringContainsString('Hola, Tienda Sol. Esta es su página de Encarbox', $respuesta->contenido);
        $this->assertStringContainsString('no la comparta', $respuesta->contenido);
        // Lo atendió el sistema: nada en la campana ni la respuesta automática
        $this->assertSame(0, $campana());
        $this->assertSame(1, WhatsappMensaje::where('direccion', 'saliente')->count());

        // Escrito a su modo, también; pero si lo pide otra vez antes de 10 minutos no le llega dos veces
        Carbon::setTestNow(now()->addMinutes(5));
        $this->llega(['type' => 'text', 'text' => ['body' => 'pasame mi LINK porfa']])->assertOk();
        $this->assertSame(1, WhatsappMensaje::where('direccion', 'saliente')->count());
        $this->assertSame(0, $campana());

        Carbon::setTestNow(now()->addMinutes(6));
        $this->llega(['type' => 'text', 'text' => ['body' => 'Perdí el enlace de mi página']])->assertOk();
        $this->assertSame(2, WhatsappMensaje::where('direccion', 'saliente')->count());
        $this->assertSame($vendedor->url(), $this->botonEnlace());
        Carbon::setTestNow();
    }

    public function test_si_el_boton_no_sale_el_enlace_va_escrito(): void
    {
        $vendedor = \App\Models\Vendedor::anotar('70000001', 'Tienda Sol');
        $this->metaRechazaBotones = true;

        $this->llega(['type' => 'text', 'text' => ['body' => 'Hola, quiero mi enlace']])->assertOk();

        $this->assertStringContainsString('Esta es su página de Encarbox, donde ve cómo van los paquetes que nos deja: ' . $vendedor->url(), (string) $this->respuesta());
    }

    public function test_quien_no_es_vendedora_o_no_pide_el_enlace_sigue_como_siempre(): void
    {
        $caja = $this->usuario('cajero');
        $campana = fn () => $caja->unreadNotifications()->where('type', AvisoPanel::class)->count();

        // No es vendedora: la respuesta automática y su mensaje en la campana, sin ningún enlace
        $this->llega(['type' => 'text', 'text' => ['body' => 'Hola, quiero el enlace de mi página de vendedor.']])->assertOk();
        $this->assertSame((string) config('encarbox.whatsapp_respuesta_automatica'), $this->respuesta());
        $this->assertNull($this->botonEnlace());
        $this->assertSame(1, $campana());

        // Una vendedora que escribe otra cosa: tampoco
        $otra = \App\Models\Vendedor::anotar('70000002', 'Tienda Luna');
        $this->llega(['type' => 'text', 'text' => ['body' => '¿A qué hora pasan por mis pedidos?'], 'from' => '59170000002'])->assertOk();
        $this->assertNull($this->botonEnlace());
        $this->assertSame((string) config('encarbox.whatsapp_respuesta_automatica'), $this->respuesta());
        $this->assertStringNotContainsString($otra->enlace, (string) WhatsappMensaje::where('direccion', 'saliente')->pluck('contenido')->implode(' '));
    }
}
