<?php

namespace Tests\Feature;

use App\Support\EnlacesWhatsapp;
use App\Models\Promocion;
use App\Services\CobroDomicilio;
use App\Services\Promociones;
use App\Services\SimuladorChat;
use App\Services\TicketImagen;
use App\Services\WhatsApp\Respuestas;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * El simulador del chat de WhatsApp para grabar videos (1 de diciembre, a pedido de Franz): encarbox.org/simulador.
 * Solo con la sesión de administradores y caja, sin buscadores, con los textos de verdad (los del webhook y del cobro)
 * y el precio de la promoción encendida, y sin guardar ni enviar nada.
 */
class SimuladorChatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Un lunes: el siguiente día hábil, el día que dice el pago confirmado, es el martes
        Carbon::setTestNow(Carbon::parse('2026-11-30 10:00', 'America/La_Paz'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function promocion(string $tipo, float $valor): Promocion
    {
        $promocion = Promocion::create(['nombre' => 'Sin micros', 'tipo' => $tipo, 'valor' => $valor, 'mensaje' => 'Hola, {nombre}.']);
        Promociones::encender($promocion, $this->usuario('admin'));

        return $promocion;
    }

    public function test_sin_sesion_lleva_al_inicio_de_sesion(): void
    {
        $this->get('/simulador')->assertRedirect(route('filament.admin.auth.login'));
    }

    public function test_el_repartidor_no_lo_abre(): void
    {
        $this->actingAs($this->usuario('repartidor'))->get('/simulador')->assertForbidden();
    }

    public function test_administradores_y_caja_lo_abren_sin_buscadores(): void
    {
        foreach (['admin', 'cajero'] as $rol) {
            $respuesta = $this->actingAs($this->usuario($rol))->get('/simulador');

            $respuesta->assertOk()
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                ->assertSee('<meta name="robots" content="noindex, nofollow">', false)
                ->assertSee(route('simulador.manifiesto'), false)
                ->assertSee('Simulador para grabar videos')
                // Es del personal: no lleva el contador de visitas
                ->assertDontSee('js/visitas-sitio.js', false);
            $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
        }

        $this->get('/robots.txt')->assertSee('Disallow: /simulador');
        $this->get('/sitemap.xml')->assertDontSee('simulador');
    }

    public function test_los_textos_son_los_del_sistema(): void
    {
        $guion = SimuladorChat::guion();
        $paquete = SimuladorChat::paquete();

        // El aviso: la plantilla de Meta con sus variables puestas, la imagen y los botones
        // El cliente de ejemplo es un varón (lo pidió Franz)
        $this->assertStringStartsWith('Hola, Alejandro Vargas. Tienda Sol le envió un paquete', $guion['aviso']['texto']);
        $this->assertStringContainsString("Número de paquete: ENB-K3A7UV\nAlmacenaje: Bs 3 por semana, se paga al recogerlo.", $guion['aviso']['texto']);
        $this->assertStringContainsString('de lunes a viernes de 9:00 a 19:00', $guion['aviso']['texto']);
        $this->assertStringNotContainsString('{{', $guion['aviso']['texto']);
        // La plantilla con el ticket como imagen (desde el 5 de diciembre): su texto y la imagen que arma el sistema
        $this->assertStringContainsString('Muestre el QR de la imagen', $guion['aviso']['texto']);
        $this->assertStringContainsString('🚗', $guion['aviso']['texto']);
        $this->assertStringStartsWith('data:image/png;base64,', $guion['aviso']['imagen']);
        $png = base64_decode(substr($guion['aviso']['imagen'], strlen('data:image/png;base64,')));
        $this->assertSame([TicketImagen::ANCHO, TicketImagen::ALTO], array_slice(getimagesizefromstring($png), 0, 2));
        $this->assertArrayNotHasKey('archivo', $guion['aviso']);
        $this->assertSame(['Quiero domicilio', 'Recoger en oficina', 'No deseo avisos'], $guion['aviso']['botones']);

        // Lo que responde el webhook y lo que manda el cobro, de donde los saca el sistema
        $this->assertSame(Respuestas::pedirUbicacion(' ENB-K3A7UV'), $guion['pedirUbicacion']);
        $this->assertSame(Respuestas::ubicacionRecibida(), $guion['ubicacionRecibida']);
        $this->assertSame(Respuestas::pedidoRegistrado(), $guion['pedidoRegistrado']);
        $this->assertSame(Respuestas::comprobanteRecibido('ENB-K3A7UV'), $guion['comprobanteRecibido']);
        $this->assertSame(EnlacesWhatsapp::partir(Respuestas::oficina($paquete, ' ENB-K3A7UV')), $guion['oficina']);
        $this->assertSame(CobroDomicilio::mensaje($paquete, conElQr: true), $guion['cobro']);
        $this->assertSame(EnlacesWhatsapp::partir(CobroDomicilio::mensajePagoConfirmado($paquete)), $guion['pagoConfirmado']);

        // Sin promoción: Bs 15 del primer tramo más Bs 3 de almacenaje, y la entrega el siguiente día hábil
        $this->assertStringContainsString('*La entrega a domicilio de su paquete ENB-K3A7UV cuesta Bs 18.*', $guion['cobro']);
        $this->assertStringContainsString('Hola, Alejandro Vargas. Le escribimos de Encarbox.', $guion['cobro']);
        $this->assertStringContainsString('Confirmamos su pago de Bs 18.', $guion['pagoConfirmado']['texto']);
        $this->assertStringContainsString('el martes 1 de diciembre', $guion['pagoConfirmado']['texto']);
        // Como por WhatsApp (4 de diciembre): el seguimiento en un botón y la oficina como pin
        $this->assertSame(['texto' => 'Ver mi paquete', 'url' => url('/seguimiento/ENB-K3A7UV')], $guion['oficina']['boton']);
        $this->assertTrue($guion['oficina']['oficina']);
        $this->assertSame(['domicilio' => 'Bs 15', 'normal' => 'Bs 15', 'almacenaje' => 'Bs 3', 'total' => 'Bs 18', 'promocion' => null], $guion['precio']);
    }

    public function test_con_la_promocion_encendida_el_cobro_lleva_su_precio(): void
    {
        // La del paro: Bs 5 menos en cada tramo
        $this->promocion('monto', 5);

        $guion = SimuladorChat::guion();

        $this->assertStringContainsString('cuesta Bs 13.*', $guion['cobro']);
        $this->assertStringContainsString('Confirmamos su pago de Bs 13.', $guion['pagoConfirmado']['texto']);
        $this->assertSame(['domicilio' => 'Bs 10', 'normal' => 'Bs 15', 'almacenaje' => 'Bs 3', 'total' => 'Bs 13', 'promocion' => 'Sin micros'], $guion['precio']);

        // La página lo trae también en el comprobante de ejemplo y en el QR
        $this->actingAs($this->usuario('cajero'))->get('/simulador')
            ->assertSee('Bs 13.00')
            ->assertSee('QR de ejemplo')
            ->assertSee('EJEMPLO · No es un pago real');
    }

    public function test_una_promocion_que_no_baja_el_precio_no_se_nombra(): void
    {
        // Un precio fijo más alto que el del tramo deja el de siempre (Promociones::precio)
        $this->promocion('precio', 40);

        $this->assertNull(SimuladorChat::guion()['precio']['promocion']);
        $this->assertStringContainsString('cuesta Bs 18.*', SimuladorChat::guion()['cobro']);
    }

    public function test_no_guarda_ni_envia_nada(): void
    {
        Http::fake();
        $tablas = ['packages', 'movimientos', 'whatsapp_mensajes', 'vendedores', 'impresiones', 'bitacora'];
        $antes = collect($tablas)->mapWithKeys(fn (string $t): array => [$t => DB::table($t)->count()]);

        $this->actingAs($this->usuario('admin'))->get('/simulador')->assertOk();

        $this->assertSame($antes->all(), collect($tablas)->mapWithKeys(fn (string $t): array => [$t => DB::table($t)->count()])->all());
        Http::assertNothingSent();
    }

    public function test_el_manifiesto_es_publico_y_lo_abre_como_app(): void
    {
        $this->get('/simulador/manifiesto')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json')
            ->assertJson([
                'start_url' => '/simulador',
                'scope' => '/simulador',
                'display' => 'standalone',
                'theme_color' => '#ffffff',
            ])
            ->assertJsonCount(2, 'icons');
    }
}
