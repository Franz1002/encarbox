<?php

namespace Tests\Feature;

use App\Jobs\AvisarAlCelular;
use App\Models\Package;
use App\Models\PedidoVendedor;
use App\Models\WhatsappMensaje;
use App\Services\AvisoDestinatario;
use App\Services\MarcarUbicacion;
use App\Services\PedidosVendedor;
use App\Services\WhatsApp\AvisosWhatsapp;
use App\Services\WhatsApp\PlantillasNuevas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Un pedido de la tienda en línea a domicilio (9 de diciembre, mira "Tienda en línea"): la tienda manda la dirección, el
 * aviso pide la ubicación de una vez y, con la ubicación, el domicilio queda pedido sin preguntar la referencia. Meta se
 * simula.
 */
class DomicilioTiendaTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'clave-de-prueba-de-la-tienda';

    private const SECRETO = 'secreto-de-prueba';

    private const DIRECCION = 'Zona Norte, Av. América 123. Portón negro';

    /** Lo que Meta dice de la plantilla del domicilio de la tienda (null: todavía no existe). */
    private ?string $estadoPlantilla = 'APPROVED';

    private int $mensajes = 0;

    /** Otras plantillas que Meta dice que aprobó. */
    private array $tambien = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'encarbox.tienda_token' => self::CLAVE,
            'encarbox.whatsapp_api_enabled' => true,
            'services.whatsapp.token' => 'token-de-prueba',
            'services.whatsapp.phone_number_id' => '100000000000001',
            'services.whatsapp.waba_id' => '300000000000003',
            'services.whatsapp.app_secret' => self::SECRETO,
        ]);

        $enviados = 0;
        Http::fake(function (Request $r) use (&$enviados) {
            $ruta = (string) parse_url($r->url(), PHP_URL_PATH);

            if (str_ends_with($ruta, '/message_templates')) {
                return Http::response(['data' => $this->estadoPlantilla === null ? []
                    : [['name' => PlantillasNuevas::AVISO_DOMICILIO, 'status' => $this->estadoPlantilla], ...array_map(fn (string $n): array => ['name' => $n, 'status' => 'APPROVED'], $this->tambien)]]);
            }

            if (str_ends_with($ruta, '/media')) {
                return Http::response(['id' => 'media-1']);
            }

            return Http::response(['messages' => [['id' => 'wamid.salida.' . (++$enviados)]]]);
        });
    }

    /** Un pedido confirmado en la tienda, como lo manda la tienda: a domicilio. */
    private function pedidoTienda(array $mas = []): array
    {
        return $mas + [
            'numero' => 'T-0001',
            'cliente_nombre' => 'Ana Pérez',
            'cliente_celular' => '70000001',
            'que_es' => 'T-0001: 1 Funda',
            'remitente_nombre' => 'Mi Tienda',
            'remitente_telefono' => '+59170000055',
            'entrega' => 'domicilio',
            'direccion' => self::DIRECCION,
        ];
    }

    private function mandar(array $pedido): TestResponse
    {
        return $this->postJson('/api/tienda/pedidos', $pedido, ['Authorization' => 'Bearer ' . self::CLAVE]);
    }

    /** El pedido llegó de la tienda y en la oficina se registró como paquete («Traer pedidos de un vendedor»). */
    private function registrado(array $mas = []): Package
    {
        $this->mandar($this->pedidoTienda($mas))->assertOk();
        $paquete = $this->paquete(['remitente_nombre' => 'Mi Tienda', 'remitente_telefono' => '70000055', 'destinatario_nombre' => 'Ana Pérez']);
        PedidosVendedor::registrar(PedidoVendedor::query()->where('tienda_pedido', $mas['numero'] ?? 'T-0001')->sole()->id, $paquete, 'x');

        return $paquete;
    }

    /** La plantilla que salió, como la recibió Meta. */
    private function plantillaEnviada(): array
    {
        $r = collect(Http::recorded())->map(fn (array $par) => $par[0])
            ->first(fn (Request $r): bool => ($r['type'] ?? null) === 'template');

        $this->assertNotNull($r, 'No salió ninguna plantilla');

        return $r['template'];
    }

    /** Lo que Meta manda al webhook, firmado. */
    private function llega(array $mensaje): TestResponse
    {
        $mensaje += ['from' => '59170000001', 'id' => 'wamid.entrada.' . (++$this->mensajes), 'timestamp' => (string) time()];
        $cuerpo = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '200000000000002', 'changes' => [[
            'field' => 'messages',
            'value' => ['messaging_product' => 'whatsapp', 'messages' => [$mensaje]],
        ]]]]]);

        return $this->call('POST', '/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $cuerpo, self::SECRETO),
        ], $cuerpo);
    }

    /** Lo último que el sistema le respondió al cliente (sin el pin de la oficina). */
    private function respuesta(): ?string
    {
        return WhatsappMensaje::where('direccion', 'saliente')->where('tipo', '!=', 'location')->latest('id')->value('contenido');
    }

    public function test_la_tienda_manda_si_es_a_domicilio_y_su_direccion(): void
    {
        $this->mandar($this->pedidoTienda(['direccion' => "  Zona Norte,\n Av. América 123  "]))->assertOk();
        $this->mandar($this->pedidoTienda(['numero' => 'T-0002', 'entrega' => 'oficina']))->assertOk();
        // La tienda de antes no mandaba la entrega: para retirar en la oficina, como siempre
        $this->mandar(array_diff_key($this->pedidoTienda(['numero' => 'T-0003']), ['entrega' => 1, 'direccion' => 1]))->assertOk();

        $pedidos = PedidoVendedor::query()->get()->keyBy('tienda_pedido');
        $this->assertSame(['domicilio', 'Zona Norte, Av. América 123'], [$pedidos['T-0001']->tienda_entrega, $pedidos['T-0001']->tienda_direccion]);
        $this->assertSame(['oficina', null], [$pedidos['T-0002']->tienda_entrega, $pedidos['T-0002']->tienda_direccion]);
        $this->assertSame(['oficina', null], [$pedidos['T-0003']->tienda_entrega, $pedidos['T-0003']->tienda_direccion]);

        // La tienda lo corrige mientras sigue por traer: se pone al día
        $this->mandar($this->pedidoTienda(['entrega' => 'oficina']))->assertOk();
        $this->assertSame(['oficina', null], [$pedidos['T-0001']->fresh()->tienda_entrega, $pedidos['T-0001']->fresh()->tienda_direccion]);
    }

    public function test_el_aviso_pide_la_ubicacion_de_una_vez(): void
    {
        $paquete = $this->registrado();

        app(AvisosWhatsapp::class)->avisarDestinatario($paquete);

        $plantilla = $this->plantillaEnviada();
        $this->assertSame(PlantillasNuevas::AVISO_DOMICILIO, $plantilla['name']);

        // Sin encabezado que subir y sin el almacenaje: el cobro dice cuánto es todo junto
        $cuerpo = collect($plantilla['components'])->firstWhere('type', 'body');
        $this->assertSame(['nombre_destinatario', 'nombre_remitente', 'numero_paquete', 'horario'], array_column($cuerpo['parameters'], 'parameter_name'));
        Http::assertNotSent(fn (Request $r): bool => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/media'));

        // «Enviar mi ubicación» hace lo mismo que «Quiero domicilio»
        $this->assertSame(
            ["DOMICILIO:{$paquete->id}", "OFICINA:{$paquete->id}", "BAJA:{$paquete->id}"],
            collect($plantilla['components'])->where('type', 'button')->map(fn (array $b): string => $b['parameters'][0]['payload'])->values()->all(),
        );

        // Cuenta como el aviso: no sale como «no salió» ni se manda dos veces
        $this->assertContains(PlantillasNuevas::AVISO_DOMICILIO, AvisoDestinatario::plantillas());
        $this->assertSame(PlantillasNuevas::AVISO_DOMICILIO, WhatsappMensaje::where('direccion', 'saliente')->value('plantilla'));
    }

    public function test_con_la_de_la_sucursal_aprobada_sale_esa_con_la_direccion(): void
    {
        $this->tambien = [PlantillasNuevas::AVISO_DOMICILIO_SUCURSAL];
        $paquete = $this->registrado();

        app(AvisosWhatsapp::class)->avisarDestinatario($paquete);

        $plantilla = $this->plantillaEnviada();
        $this->assertSame(PlantillasNuevas::AVISO_DOMICILIO_SUCURSAL, $plantilla['name']);
        $cuerpo = collect($plantilla['components'])->firstWhere('type', 'body');
        $this->assertSame(['nombre_destinatario', 'nombre_remitente', 'numero_paquete', 'horario', 'direccion', 'consultas'], array_column($cuerpo['parameters'], 'parameter_name'));
        $this->assertSame("DOMICILIO:{$paquete->id}", collect($plantilla['components'])->where('type', 'button')->first()['parameters'][0]['payload']);
    }

    public function test_mientras_meta_no_la_aprueba_sale_el_aviso_de_siempre(): void
    {
        $this->estadoPlantilla = 'PENDING';
        app(AvisosWhatsapp::class)->avisarDestinatario($this->registrado());
        $this->assertSame(PlantillasNuevas::AVISO_PDF, $this->plantillaEnviada()['name']);
    }

    public function test_un_pedido_para_la_oficina_lleva_el_aviso_de_siempre(): void
    {
        app(AvisosWhatsapp::class)->avisarDestinatario($this->registrado(['entrega' => 'oficina']));

        $this->assertSame(PlantillasNuevas::AVISO_PDF, $this->plantillaEnviada()['name']);
    }

    public function test_con_su_ubicacion_queda_pedido_con_la_direccion_de_la_tienda(): void
    {
        Queue::fake([AvisarAlCelular::class]);
        $paquete = $this->registrado();

        // «Marcar en el mapa» trae escrita la dirección de la tienda
        $this->assertSame(self::DIRECCION, MarcarUbicacion::referencia($paquete));

        $this->llega(['type' => 'button', 'button' => ['text' => 'Enviar mi ubicación', 'payload' => "DOMICILIO:{$paquete->id}"]])->assertOk();
        $this->assertSame('esperando_ubicacion', $paquete->fresh()->domicilio_estado);

        $this->llega(['type' => 'location', 'location' => ['latitude' => -17.38, 'longitude' => -66.15]])->assertOk();

        $paquete->refresh();
        $this->assertSame('solicitado', $paquete->domicilio_estado);
        $this->assertTrue($paquete->domicilio);
        $this->assertSame('Referencia del cliente: ' . self::DIRECCION, $paquete->domicilio_direccion);
        $this->assertStringContainsString('con la dirección de su pedido: ' . self::DIRECCION, (string) $this->respuesta());

        // Ya se le puede cobrar: el aviso a quienes cobran, una vez
        Queue::assertPushed(AvisarAlCelular::class, fn (AvisarAlCelular $t): bool => $t->tipo === 'pedido' && $t->paquete === $paquete->id);
    }

    public function test_un_paquete_que_no_es_de_la_tienda_pide_la_referencia_como_siempre(): void
    {
        $paquete = $this->paquete();

        $this->llega(['type' => 'button', 'button' => ['text' => 'Quiero domicilio', 'payload' => "DOMICILIO:{$paquete->id}"]])->assertOk();
        $this->llega(['type' => 'location', 'location' => ['latitude' => -17.38, 'longitude' => -66.15]])->assertOk();

        $this->assertSame('esperando_referencia', $paquete->fresh()->domicilio_estado);
        $this->assertSame('', MarcarUbicacion::referencia($paquete));
    }
}
