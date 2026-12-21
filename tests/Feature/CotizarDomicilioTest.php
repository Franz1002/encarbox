<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Promocion;
use App\Models\WhatsappMensaje;
use App\Services\MarcarUbicacion;
use App\Services\Promociones;
use App\Services\QrCobro;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * El domicilio «como Yango» (21 de diciembre, a pedido de Franz; eligió 1A y 2A): en el mapa del cliente, el precio al
 * momento con la ruta, la promoción encendida, lo que queda lejos o fuera de la ciudad, y «Mejor lo recojo en la
 * oficina». App\Services\CotizarDomicilio. Confirmar y cobrar está en MarcarUbicacionTest.
 */
class CotizarDomicilioTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENTE = '59170000001';

    /** Una ruta corta por el centro de Cochabamba, [lat, lng]. */
    private const RECORRIDO = [[-17.391183, -66.157566], [-17.3935, -66.1590], [-17.3960, -66.1610]];

    /** Lo que mide la ruta que devuelve openrouteservice en la prueba. */
    private float $metros = 4321.4;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 10:00:00');
        config([
            'encarbox.whatsapp_api_enabled' => true,
            'services.whatsapp.token' => 'token-de-prueba',
            'services.whatsapp.phone_number_id' => '100000000000001',
            'services.openrouteservice.key' => 'clave-de-prueba',
            'services.openrouteservice.url' => null,
        ]);

        // openrouteservice: 4,3 km por calle (el tramo de 4 a 8 km, Bs 20), con su dibujo; WhatsApp, todo sale
        $enviados = 0;
        Http::fake([
            'api.heigit.org/*' => fn () => Http::response(['routes' => [['summary' => ['distance' => $this->metros, 'duration' => 600.4], 'geometry' => self::codificar(self::RECORRIDO)]]]),
            'graph.facebook.com/*' => function () use (&$enviados) {
                return Http::response(['messages' => [['id' => 'wamid.salida.' . (++$enviados)]], 'id' => 'media.' . $enviados]);
            },
        ]);

        Storage::fake('local');
        QrCobro::guardar(UploadedFile::fake()->image('qr.png', 400, 400), Carbon::now()->addMonths(3), 'Socio');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** El formato de Google para el dibujo de la ruta (como en RutaPorCalleTest). */
    private static function codificar(array $puntos): string
    {
        $sale = '';
        $antes = [0, 0];

        foreach ($puntos as $p) {
            foreach ([0, 1] as $eje) {
                $valor = (int) round($p[$eje] * 1e5);
                $d = $valor - $antes[$eje];
                $antes[$eje] = $valor;
                $d = $d < 0 ? ~($d << 1) : ($d << 1);

                while ($d >= 0x20) {
                    $sale .= chr((0x20 | ($d & 0x1f)) + 63);
                    $d >>= 5;
                }

                $sale .= chr($d + 63);
            }
        }

        return $sale;
    }

    private function paqueteDelCliente(array $columnas = ['domicilio_estado' => 'esperando_ubicacion']): Package
    {
        WhatsappMensaje::create(['direccion' => 'entrante', 'telefono' => self::CLIENTE, 'tipo' => 'text', 'contenido' => 'Hola', 'wamid' => 'wamid.e' . uniqid()]);

        return $this->paquete(['destinatario_telefono' => '+' . self::CLIENTE], $columnas);
    }

    private function enlace(Package $paquete): string
    {
        $url = MarcarUbicacion::enlace($paquete);

        return (string) parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY);
    }

    private function precio(Package $paquete, float $lat, float $lng): \Illuminate\Testing\TestResponse
    {
        return $this->postJson($this->enlace($paquete), ['accion' => 'precio', 'lat' => $lat, 'lng' => $lng]);
    }

    private function rutasPedidas(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'heigit'))->count();
    }

    public function test_el_cliente_ve_el_precio_al_momento_con_la_ruta(): void
    {
        $paquete = $this->paqueteDelCliente();

        $this->precio($paquete, -17.396, -66.161)
            ->assertOk()
            ->assertJson(['zona' => 'ok', 'total' => 23.0, 'texto' => 'Bs 23', 'promocion' => null, 'por_calle' => true])
            ->assertJsonCount(3, 'recorrido');

        // El mismo lugar otra vez (va y vuelve con el punto): no se gasta otra ruta
        $this->precio($paquete, -17.39601, -66.16101)->assertOk()->assertJson(['texto' => 'Bs 23']);
        $this->assertSame(1, $this->rutasPedidas());

        // Solo pregunta: no guarda ni cobra nada
        $this->assertSame('esperando_ubicacion', $paquete->fresh()->domicilio_estado);
        $this->assertNull($paquete->fresh()->domicilio_lat);
    }

    public function test_con_una_promocion_encendida_el_precio_baja_y_se_cobra_con_ella(): void
    {
        $promocion = Promocion::query()->create(['nombre' => 'Fin de año', 'tipo' => 'monto', 'valor' => 5, 'mensaje' => 'Promoción']);
        Promociones::encender($promocion, $this->usuario('admin'));
        $paquete = $this->paqueteDelCliente();

        $this->precio($paquete, -17.396, -66.161)->assertJson(['texto' => 'Bs 18', 'promocion' => 'Fin de año']);

        $this->post($this->enlace($paquete), ['lat' => -17.396, 'lng' => -66.161, 'referencia' => 'Portón negro']);
        $p = $paquete->fresh();
        $this->assertSame('esperando_pago', $p->domicilio_estado);
        $this->assertSame(15.0, (float) $p->domicilio_monto);
        $this->assertSame($promocion->getKey(), (int) $p->domicilio_promocion_id);
    }

    public function test_lejos_se_coordina_y_fuera_de_la_ciudad_no_hay_precio(): void
    {
        // 40 km por calle: más que el último tramo
        $this->metros = 40000;
        $paquete = $this->paqueteDelCliente();

        $this->precio($paquete, -17.30, -66.40)->assertOk()->assertJson(['zona' => 'lejos', 'total' => null]);
        $this->precio($paquete, -16.50, -68.15)->assertOk()->assertJson(['zona' => 'fuera']);

        // Si confirma lo lejano, queda pedido para que el personal coordine, sin cobro
        $enlace = $this->enlace($paquete);
        $this->post($enlace, ['lat' => -17.30, 'lng' => -66.40, 'referencia' => 'Casa de campo'])->assertRedirect($enlace);
        $this->assertSame('solicitado', $paquete->fresh()->domicilio_estado);
        $this->assertNull($paquete->fresh()->domicilio_monto);
        $this->get($enlace)->assertOk()->assertSee('le escribiremos por WhatsApp para coordinar');
    }

    public function test_mejor_lo_recojo_en_la_oficina_cancela_el_domicilio(): void
    {
        $paquete = $this->paqueteDelCliente();
        $enlace = $this->enlace($paquete);

        $this->post($enlace, ['accion' => 'oficina'])->assertRedirect($enlace);

        $p = $paquete->fresh();
        $this->assertNull($p->domicilio_estado);
        $this->assertFalse((bool) $p->domicilio);
        // Le llega dónde y cuándo retirarlo, como con «Retiro en oficina»
        $this->assertStringContainsString('Puede retirar su paquete ' . $paquete->codigo, WhatsappMensaje::where('direccion', 'saliente')->pluck('contenido')->implode(' '));
        $this->get($enlace)->assertOk()->assertSee('Lo esperamos en la oficina');

        // Con un pedido ya hecho y sin cobrar, también: deja de ser a domicilio
        $pedido = $this->paqueteDelCliente(['domicilio' => true, 'domicilio_estado' => 'solicitado', 'domicilio_lat' => -17.40, 'domicilio_lng' => -66.16]);
        $this->post($this->enlace($pedido), ['accion' => 'oficina']);
        $this->assertFalse((bool) $pedido->fresh()->domicilio);
    }

    public function test_ya_cobrado_o_sin_la_firma_no_da_precio(): void
    {
        $cobrado = $this->paqueteDelCliente(['domicilio' => true, 'domicilio_estado' => 'esperando_pago', 'domicilio_lat' => -17.40, 'domicilio_lng' => -66.16]);
        $this->precio($cobrado, -17.396, -66.161)->assertStatus(422);
        $this->post($this->enlace($cobrado), ['accion' => 'oficina']);
        $this->assertSame('esperando_pago', $cobrado->fresh()->domicilio_estado, 'ya cobrado, la oficina la coordina el personal');

        $paquete = $this->paqueteDelCliente();
        $this->postJson('/ubicacion/' . $paquete->codigo, ['accion' => 'precio', 'lat' => -17.396, 'lng' => -66.161])->assertForbidden();
        $this->assertSame(0, $this->rutasPedidas());
    }
}
