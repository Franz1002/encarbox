<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\WhatsappMensaje;
use App\Services\MarcarUbicacion;
use App\Services\UsoMapas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Marcar en el mapa dónde recibir el paquete (4 de diciembre, a pedido de Franz: muchos clientes no lograban mandar
 * su ubicación por WhatsApp). App\Services\MarcarUbicacion y UbicacionClienteController.
 */
class MarcarUbicacionTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETO = 'secreto-de-prueba';

    private const CLIENTE = '59170000001';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'encarbox.whatsapp_api_enabled' => true,
            'services.whatsapp.token' => 'token-de-prueba',
            'services.whatsapp.phone_number_id' => '100000000000001',
            'services.whatsapp.app_secret' => self::SECRETO,
        ]);

        $enviados = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$enviados) {
            return Http::response(['messages' => [['id' => 'wamid.salida.' . (++$enviados)]]]);
        }]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function paqueteDelCliente(array $columnas = []): Package
    {
        return $this->paquete(['destinatario_telefono' => '+' . self::CLIENTE], $columnas);
    }

    /** El cliente toca «Quiero domicilio» en el aviso. */
    private function quiereDomicilio(Package $paquete): void
    {
        $cuerpo = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2', 'changes' => [[
            'field' => 'messages',
            'value' => ['messaging_product' => 'whatsapp', 'messages' => [[
                'from' => self::CLIENTE, 'id' => 'wamid.entrada.' . uniqid(), 'timestamp' => (string) time(),
                'type' => 'button', 'button' => ['text' => 'Quiero domicilio', 'payload' => 'DOMICILIO:' . $paquete->id],
            ]]],
        ]]]]]);

        $this->call('POST', '/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $cuerpo, self::SECRETO),
        ], $cuerpo)->assertOk();
    }

    /** La dirección del botón «Marcar en el mapa», sin el dominio (para pedirla en la prueba). */
    private function enlace(Package $paquete): string
    {
        $url = MarcarUbicacion::enlace($paquete);

        return (string) parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY);
    }

    public function test_al_pedir_la_ubicacion_llega_tambien_marcar_en_el_mapa(): void
    {
        $paquete = $this->paqueteDelCliente();

        $this->quiereDomicilio($paquete);

        $boton = WhatsappMensaje::where('direccion', 'saliente')->where('payload->interactive->type', 'cta_url')->latest('id')->first();
        $this->assertNotNull($boton);
        $parametros = $boton->payload['interactive']['action']['parameters'];
        $this->assertSame('Marcar en el mapa', $parametros['display_text']);
        $this->assertStringContainsString('/ubicacion/' . $paquete->codigo . '?expires=', $parametros['url']);

        // Y el pedido de la ubicación de WhatsApp sigue saliendo antes
        $this->assertTrue(WhatsappMensaje::where('payload->interactive->type', 'location_request_message')->exists());

        $this->get((string) parse_url($parametros['url'], PHP_URL_PATH) . '?' . parse_url($parametros['url'], PHP_URL_QUERY))
            ->assertOk()
            ->assertSee('¿Dónde le llevamos su paquete?')
            ->assertSee('Usar mi ubicación')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_sin_la_firma_o_vencido_no_muestra_nada(): void
    {
        $paquete = $this->paqueteDelCliente(['domicilio_estado' => 'esperando_ubicacion']);
        $otro = $this->paqueteDelCliente(['domicilio_estado' => 'esperando_ubicacion']);

        $this->get('/ubicacion/' . $paquete->codigo)->assertForbidden()->assertSee('Este enlace ya no sirve')->assertDontSee('seg-talon__codigo');

        // La firma de un paquete no sirve para otro
        $enlace = $this->enlace($paquete);
        $this->get(str_replace($paquete->codigo, $otro->codigo, $enlace))->assertForbidden();

        // A los 7 días vence
        $this->travel(MarcarUbicacion::DIAS_ENLACE + 1)->days();
        $this->get($enlace)->assertForbidden();
        $this->post($enlace, ['lat' => -17.4, 'lng' => -66.16, 'referencia' => 'Portón negro'])->assertForbidden();
        $this->assertSame('esperando_ubicacion', $paquete->fresh()->domicilio_estado);
    }

    public function test_marcar_el_lugar_pide_el_domicilio_como_por_whatsapp(): void
    {
        $paquete = $this->paqueteDelCliente(['domicilio_estado' => 'esperando_ubicacion']);
        // Escribió hace poco: la confirmación por WhatsApp sale gratis
        WhatsappMensaje::create(['direccion' => 'entrante', 'telefono' => self::CLIENTE, 'tipo' => 'text', 'contenido' => 'Hola', 'wamid' => 'wamid.e1']);
        $enlace = $this->enlace($paquete);

        $this->post($enlace, ['lat' => '-17.4012345', 'lng' => '-66.1598765', 'referencia' => '  Casa de dos pisos,   portón negro '])
            ->assertRedirect($enlace);

        $p = $paquete->fresh();
        $this->assertSame('solicitado', $p->domicilio_estado);
        $this->assertTrue((bool) $p->domicilio);
        $this->assertEqualsWithDelta(-17.4012345, (float) $p->domicilio_lat, 0.0000001);
        $this->assertEqualsWithDelta(-66.1598765, (float) $p->domicilio_lng, 0.0000001);
        $this->assertStringContainsString('Referencia del cliente: Casa de dos pisos, portón negro', $p->domicilio_direccion);
        $this->assertStringContainsString('Marcó el lugar en el mapa', $p->domicilio_direccion);
        $this->assertNotNull($p->domicilio_fecha);

        // Se lo confirmamos por WhatsApp: el texto con su referencia y, abajo, el pin del lugar que marcó
        $salientes = WhatsappMensaje::where('direccion', 'saliente')->orderBy('id')->get();
        $texto = $salientes->firstWhere('tipo', 'text');
        $this->assertStringContainsString('recibimos el lugar donde quiere recibir su paquete ' . $paquete->codigo, (string) $texto->contenido);
        $this->assertStringContainsString('Referencia: Casa de dos pisos, portón negro', (string) $texto->contenido);
        $pin = $salientes->firstWhere('tipo', 'location');
        $this->assertNotNull($pin);
        $this->assertSame('Lugar de entrega', $pin->payload['location']['name']);
        $this->assertEqualsWithDelta(-17.4012345, $pin->payload['location']['latitude'], 0.0000001);

        $this->get($enlace)->assertOk()->assertSee('Guardamos su lugar de entrega')
            ->assertSee('También se lo confirmamos en su WhatsApp');
    }

    public function test_sin_escribir_hace_24_horas_no_se_le_promete_el_whatsapp(): void
    {
        $paquete = $this->paqueteDelCliente(['domicilio_estado' => 'esperando_ubicacion']);
        $enlace = $this->enlace($paquete);

        $this->post($enlace, ['lat' => -17.40, 'lng' => -66.16, 'referencia' => 'Portón negro'])->assertRedirect($enlace);

        $this->assertSame('solicitado', $paquete->fresh()->domicilio_estado);
        $this->assertSame(0, WhatsappMensaje::where('direccion', 'saliente')->count(), 'fuera de las 24 horas no sale nada');
        $this->get($enlace)->assertOk()->assertSee('Guardamos su lugar de entrega')
            ->assertDontSee('También se lo confirmamos en su WhatsApp');
    }

    public function test_en_la_demo_la_pagina_muestra_lo_que_le_llegaria(): void
    {
        config(['encarbox.demo' => true]);
        $paquete = $this->paqueteDelCliente(['domicilio_estado' => 'esperando_ubicacion']);
        WhatsappMensaje::create(['direccion' => 'entrante', 'telefono' => self::CLIENTE, 'tipo' => 'text', 'contenido' => 'Hola', 'wamid' => 'wamid.e1']);
        $enlace = $this->enlace($paquete);

        $this->post($enlace, ['lat' => -17.40, 'lng' => -66.16, 'referencia' => 'Portón negro']);

        $this->get($enlace)->assertOk()
            ->assertSee('Demo · Esto le llegaría por WhatsApp')
            ->assertSee('recibimos el lugar donde quiere recibir su paquete')
            ->assertSee('[Ubicación en el mapa: Lugar de entrega, Portón negro]', false);
    }

    public function test_usa_el_mapa_de_mapbox_si_esta_en_uso_y_cuenta_la_carga(): void
    {
        $paquete = $this->paqueteDelCliente(['domicilio_estado' => 'esperando_ubicacion']);
        $enlace = $this->enlace($paquete);

        // Sin clave: el mapa propio, sin contar nada
        config(['services.mapbox.token' => null]);
        $this->get($enlace)->assertOk()->assertDontSee('window.EncarboxMapbox', false);
        $this->assertSame(0, UsoMapas::hoy(UsoMapas::MAPBOX));

        config(['services.mapbox.token' => 'pk.prueba-de-mapbox', 'services.mapbox.estilos.calles' => 'mapbox://styles/mapbox/streets-v12']);
        $this->get($enlace)->assertOk()
            ->assertSee('window.EncarboxMapbox', false)
            ->assertSee('streets-v12', false)
            ->assertDontSee('dark-v11', false);
        $this->assertSame(1, UsoMapas::hoy(UsoMapas::MAPBOX), 'cada vez que se abre la página es una carga');

        // Con el interruptor de «Uso de mapas» apagado, vuelve al propio
        UsoMapas::encender(false);
        $this->get($enlace)->assertOk()->assertDontSee('window.EncarboxMapbox', false);
        $this->assertSame(1, UsoMapas::hoy(UsoMapas::MAPBOX));
    }

    public function test_lo_puede_corregir_mientras_no_le_cobraron(): void
    {
        $paquete = $this->paqueteDelCliente(['domicilio_estado' => 'esperando_ubicacion']);
        $enlace = $this->enlace($paquete);

        $this->post($enlace, ['lat' => -17.40, 'lng' => -66.16, 'referencia' => 'Portón negro']);
        $this->post($enlace, ['lat' => -17.41, 'lng' => -66.17, 'referencia' => 'Portón verde, al lado de la farmacia']);

        $p = $paquete->fresh();
        $this->assertSame('solicitado', $p->domicilio_estado);
        $this->assertEqualsWithDelta(-17.41, (float) $p->domicilio_lat, 0.0000001);
        $this->assertSame(1, substr_count($p->domicilio_direccion, 'Referencia del cliente:'), 'queda solo la de ahora');
        $this->assertStringContainsString('Portón verde', $p->domicilio_direccion);
        $this->assertSame('Portón verde, al lado de la farmacia', MarcarUbicacion::referencia($p));

        // La página trae lo guardado para corregirlo
        $this->get($enlace)->assertOk()->assertSee('Portón verde, al lado de la farmacia')->assertSee('Guardar el lugar');
    }

    public function test_con_el_cobro_enviado_ya_no_se_cambia(): void
    {
        $paquete = $this->paqueteDelCliente([
            'domicilio' => true, 'domicilio_estado' => 'esperando_pago',
            'domicilio_lat' => -17.40, 'domicilio_lng' => -66.16,
        ]);
        $enlace = $this->enlace($paquete);

        $this->get($enlace)->assertOk()->assertSee('Su lugar de entrega ya está guardado')->assertDontSee('Usar mi ubicación');
        $this->post($enlace, ['lat' => -17.41, 'lng' => -66.17, 'referencia' => 'Otro lugar'])->assertRedirect($enlace);

        $p = $paquete->fresh();
        $this->assertSame('esperando_pago', $p->domicilio_estado);
        $this->assertEqualsWithDelta(-17.40, (float) $p->domicilio_lat, 0.0000001);
    }

    public function test_lo_que_falta_se_dice_en_palabras(): void
    {
        $paquete = $this->paqueteDelCliente(['domicilio_estado' => 'esperando_ubicacion']);
        $enlace = $this->enlace($paquete);

        $this->post($enlace, ['referencia' => 'Portón negro'])->assertSessionHasErrors('lugar');
        $this->post($enlace, ['lat' => -16.5, 'lng' => -68.15, 'referencia' => 'Portón negro'])
            ->assertSessionHasErrors(['lugar' => 'Ese lugar queda fuera de Cochabamba: mueva el punto hasta su casa.']);
        $this->post($enlace, ['lat' => -17.40, 'lng' => -66.16, 'referencia' => 'x'])->assertSessionHasErrors('referencia');

        $this->assertSame('esperando_ubicacion', $paquete->fresh()->domicilio_estado);
    }

    public function test_no_va_a_los_buscadores(): void
    {
        $this->get('/robots.txt')->assertSee('Disallow: /ubicacion/');
    }
}
