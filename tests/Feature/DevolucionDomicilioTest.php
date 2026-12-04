<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Filament\Pages\MapaDomicilios;
use App\Filament\Pages\MiRuta;
use App\Filament\Resources\PackageResource\Pages\PaquetesEnOficina;
use App\Models\Bitacora;
use App\Models\CierreCaja;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\User;
use App\Models\WhatsappMensaje;
use App\Services\CobroDomicilio;
use App\Services\DevolucionDomicilio;
use App\Services\SeguimientoPaquete;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * La devolución del domicilio (App\Services\DevolucionDomicilio), como la decidió Franz el 17 y el 18 de noviembre:
 * con la entrega pagada, "Retiro en oficina" pregunta con dos botones; si lo recoge, deja de ser a domicilio y lo
 * que pagó por la entrega se le devuelve en la oficina, al entregarle el paquete (efectivo o transferencia, como
 * salida de la caja), sin decirle por WhatsApp cuánto. Con el paquete en camino no se cambia: se le dice al
 * cliente y se avisa en el mapa y en Mi ruta.
 */
class DevolucionDomicilioTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETO = 'secreto-de-prueba';

    private const CLIENTE = '59170000001';

    private int $mensajes = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Un martes a media mañana: la entrega pagada es para el miércoles 18
        Carbon::setTestNow('2026-11-17 10:00:00');

        config([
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

    /** Un domicilio cobrado (Bs 15 + Bs 3 de almacenaje) y pagado por QR, para el miércoles 18. */
    private function pagado(array $columnas = []): Package
    {
        $paquete = $this->paquete([], [
            'domicilio' => true,
            'domicilio_estado' => 'solicitado',
            'domicilio_lat' => -17.40,
            'domicilio_lng' => -66.15,
        ]);

        CobroDomicilio::cobrar($paquete, 15);
        CobroDomicilio::confirmarPago($paquete->fresh(), Carbon::parse('2026-11-18'));

        if ($columnas !== []) {
            $paquete->forceFill($columnas)->save();
        }

        return $paquete->fresh();
    }

    /** Lo que Meta manda al webhook, firmado. */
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

    /** Un botón de la plantilla del aviso ("Retiro en oficina", "Quiero domicilio"). */
    private function boton(string $accion, Package $paquete): TestResponse
    {
        return $this->llega(['type' => 'button', 'button' => ['text' => $accion, 'payload' => $accion . ':' . $paquete->id]]);
    }

    /** Un botón de los que manda el sistema: vuelve como mensaje interactivo, con su id. */
    private function toca(string $id, string $titulo = 'Botón'): TestResponse
    {
        return $this->llega(['type' => 'interactive', 'interactive' => [
            'type' => 'button_reply',
            'button_reply' => ['id' => $id, 'title' => $titulo],
        ]]);
    }

    private function ultimoEnviado(): ?WhatsappMensaje
    {
        return WhatsappMensaje::where('direccion', 'saliente')->latest('id')->first();
    }

    private function respuesta(): ?string
    {
        // El pin de la oficina va después del texto (4 de diciembre): la respuesta es el mensaje de antes
        return WhatsappMensaje::where('direccion', 'saliente')->where('tipo', '!=', 'location')->latest('id')->value('contenido');
    }

    /** La dirección del botón del último mensaje con botón (App\Support\EnlacesWhatsapp). */
    private function botonEnlace(): ?string
    {
        $mensaje = WhatsappMensaje::where('direccion', 'saliente')->where('payload->interactive->type', 'cta_url')->latest('id')->first();

        return $mensaje?->payload['interactive']['action']['parameters']['url'] ?? null;
    }

    /** La pantalla de Entregar paquete con ese paquete abierto. */
    private function entregar(Package $paquete)
    {
        return Livewire::test(EntregaPaquete::class)->call('seleccionar', $paquete->id);
    }

    /* ---------- Por WhatsApp ---------- */

    public function test_retiro_en_oficina_con_la_entrega_pagada_pregunta_con_dos_botones(): void
    {
        $paquete = $this->pagado();

        $this->boton('OFICINA', $paquete)->assertOk();

        $pregunta = $this->ultimoEnviado();
        $this->assertSame('interactive', $pregunta->tipo);
        $this->assertSame(
            "Su entrega a domicilio del paquete {$paquete->codigo} ya está pagada para el miércoles 18 de noviembre. ¿Prefiere recogerlo en nuestra oficina?",
            $pregunta->contenido,
        );
        $this->assertSame(
            [['type' => 'reply', 'reply' => ['id' => 'RECOJO:' . $paquete->id, 'title' => 'Sí, lo recojo']],
             ['type' => 'reply', 'reply' => ['id' => 'LLEVAR:' . $paquete->id, 'title' => 'No, tráiganmelo']]],
            $pregunta->payload['interactive']['action']['buttons'],
        );

        // Preguntar no cambia nada
        $paquete->refresh();
        $this->assertTrue($paquete->domicilio);
        $this->assertSame('programado', $paquete->domicilio_estado);
        $this->assertNull($paquete->devolucion_pedida_at);
    }

    public function test_si_lo_recoge_pasa_a_la_oficina_sin_decirle_cuanto_se_le_devuelve(): void
    {
        $repartidor = $this->usuario('repartidor');
        $paquete = $this->pagado(['domicilio_repartidor_id' => $repartidor->id, 'domicilio_repartidor' => $repartidor->name]);

        $this->toca('RECOJO:' . $paquete->id, 'Sí, lo recojo')->assertOk();

        $paquete->refresh();
        $this->assertFalse($paquete->domicilio, 'sale del mapa y de Mi ruta');
        $this->assertNull($paquete->domicilio_estado);
        $this->assertNull($paquete->domicilio_fecha);
        $this->assertNull($paquete->domicilio_repartidor_id);
        $this->assertSame('15.00', (string) $paquete->devolucion_monto);
        $this->assertTrue($paquete->devolucion_pedida_at->eq(now()));
        $this->assertSame(15.0, DevolucionDomicilio::pendiente($paquete));
        // Lo pagado queda: el almacenaje cuenta al entregarlo
        $this->assertNotNull($paquete->domicilio_pagado_at);
        $this->assertSame(3.0, (float) $paquete->almacenaje_pagado);

        $respuesta = $this->respuesta();
        $this->assertStringContainsString("Listo. Puede recoger su paquete {$paquete->codigo} en nuestra oficina.", $respuesta);
        $this->assertStringContainsString(config('encarbox.sitio.direccion'), $respuesta);
        $this->assertStringContainsString('Lo que pagó por la entrega a domicilio lo arreglamos aquí, al recogerlo.', $respuesta);
        $this->assertStringContainsString('Puede ver su paquete con el botón de abajo.', $respuesta);
        $this->assertSame(SeguimientoPaquete::enlace($paquete), $this->botonEnlace());
        $this->assertSame(1, WhatsappMensaje::where('direccion', 'saliente')->where('tipo', 'location')->count(), 'y el pin de la oficina');
        // Lo pidieron los socios: al cliente no se le dice cuánto se le devuelve
        $this->assertStringNotContainsString('Bs', $respuesta);
        $this->assertStringNotContainsString('15.00', $respuesta);
        $this->assertStringNotContainsString('devol', $respuesta);

        $anotado = Bitacora::where('descripcion', 'Pasó a retiro en oficina el domicilio pagado de ' . $paquete->codigo)->sole();
        $this->assertSame('cobros', $anotado->area);
        $this->assertSame(['A devolver al entregarlo: Bs 15', 'Desde: WhatsApp (el cliente tocó "Sí, lo recojo")'], $anotado->lineas());

        // En el seguimiento de la web queda "en la oficina", sin montos
        $estado = SeguimientoPaquete::estado($paquete);
        $this->assertSame('oficina', $estado['clave']);
        $this->assertStringNotContainsString('Bs', json_encode($estado, JSON_UNESCAPED_UNICODE));
    }

    public function test_tocar_dos_veces_si_lo_recojo_responde_lo_mismo_y_anota_una_vez(): void
    {
        $paquete = $this->pagado();

        $this->toca('RECOJO:' . $paquete->id)->assertOk();
        $primera = $this->respuesta();
        $this->toca('RECOJO:' . $paquete->id)->assertOk();
        // Y "Retiro en oficina" otra vez, en el aviso: lo mismo
        $this->boton('OFICINA', $paquete)->assertOk();

        $this->assertSame($primera, $this->respuesta());
        $this->assertSame(3, WhatsappMensaje::where('direccion', 'saliente')->where('contenido', $primera)->count());
        $this->assertSame(1, Bitacora::where('descripcion', 'like', 'Pasó a retiro en oficina%')->count());
        $this->assertSame('15.00', (string) $paquete->fresh()->devolucion_monto);
    }

    public function test_si_prefiere_que_se_lo_lleven_todo_sigue_igual(): void
    {
        $paquete = $this->pagado();

        $this->toca('LLEVAR:' . $paquete->id, 'No, tráiganmelo')->assertOk();

        $this->assertSame("Perfecto. Le llevamos su paquete {$paquete->codigo} el miércoles 18 de noviembre, como quedamos.", $this->respuesta());
        $paquete->refresh();
        $this->assertTrue($paquete->domicilio);
        $this->assertSame('programado', $paquete->domicilio_estado);
        $this->assertNull($paquete->devolucion_pedida_at);
    }

    public function test_con_el_paquete_en_camino_se_le_dice_y_se_avisa_a_quien_lo_lleva(): void
    {
        $repartidor = $this->usuario('repartidor');
        $paquete = $this->pagado(['domicilio_estado' => 'en_ruta', 'domicilio_repartidor_id' => $repartidor->id, 'domicilio_fecha' => '2026-11-17']);

        Carbon::setTestNow('2026-11-17 14:05:00');
        $this->boton('OFICINA', $paquete)->assertOk();

        $this->assertSame(
            "Su paquete {$paquete->codigo} ya salió con el repartidor y llega hoy. Si no va a estar, avísenos por aquí.\n\n"
            . 'Puede ver por dónde va con el botón de abajo.',
            $this->respuesta(),
        );
        $this->assertSame(SeguimientoPaquete::enlace($paquete), $this->botonEnlace());

        // No cambia: sigue en camino, sin devolución, con el aviso para el personal y el repartidor
        $paquete->refresh();
        $this->assertTrue($paquete->domicilio);
        $this->assertSame('en_ruta', $paquete->domicilio_estado);
        $this->assertNull($paquete->devolucion_pedida_at);
        $aviso = 'El cliente pidió recogerlo en la oficina (a las 14:05). Ya sabe que va en camino: llámalo antes de ir.';
        $this->assertSame($aviso, DevolucionDomicilio::aviso($paquete));

        // Lo ve quien lo lleva, en Mi ruta, y el personal, en el mapa
        $this->actingAs($repartidor);
        Livewire::test(MiRuta::class)
            ->call('misDomicilios')
            ->assertReturned(fn ($datos) => count($datos) === 1 && $datos[0]['aviso_cliente'] === $aviso);

        $this->actingAs($this->usuario('cajero'));
        Livewire::test(MapaDomicilios::class)
            ->call('cargar', now()->toDateString(), null)
            ->assertReturned(fn ($datos) => collect($datos)->firstWhere('id', $paquete->id)['aviso_cliente'] === $aviso);

        // Otro día, con la fecha; entregado, ya no
        Carbon::setTestNow('2026-11-18 09:00:00');
        $this->assertSame(
            'El cliente pidió recogerlo en la oficina (a las 14:05 del 17 de noviembre). Ya sabe que va en camino: llámalo antes de ir.',
            DevolucionDomicilio::aviso($paquete),
        );
        $paquete->forceFill(['estado' => 'entregado'])->save();
        $this->assertNull(DevolucionDomicilio::aviso($paquete->fresh()));
    }

    public function test_si_toca_si_lo_recojo_cuando_ya_salio_no_se_cambia(): void
    {
        $paquete = $this->pagado();
        $this->boton('OFICINA', $paquete)->assertOk();

        // Mientras tanto, el repartidor salió a ruta
        $paquete->forceFill(['domicilio_estado' => 'en_ruta'])->save();
        $this->toca('RECOJO:' . $paquete->id)->assertOk();

        $paquete->refresh();
        $this->assertTrue($paquete->domicilio);
        $this->assertSame('en_ruta', $paquete->domicilio_estado);
        $this->assertNull($paquete->devolucion_pedida_at);
        $this->assertNotNull($paquete->domicilio_pide_oficina_at);
        $this->assertStringContainsString('ya salió con el repartidor', $this->respuesta());
    }

    public function test_un_domicilio_sin_pagar_se_quita_al_elegir_retiro_en_oficina(): void
    {
        $paquete = $this->paquete([], ['domicilio' => true, 'domicilio_estado' => 'solicitado', 'domicilio_lat' => -17.40, 'domicilio_lng' => -66.15]);
        CobroDomicilio::cobrar($paquete, 15);

        $this->boton('OFICINA', $paquete)->assertOk();

        $paquete->refresh();
        $this->assertFalse($paquete->domicilio);
        $this->assertNull($paquete->domicilio_estado);
        $this->assertNull($paquete->devolucion_pedida_at, 'no pagó: no hay nada que devolver');
        $this->assertStringContainsString("Puede retirar su paquete {$paquete->codigo} en nuestra oficina", $this->respuesta());

        $anotado = Bitacora::where('descripcion', 'Quitó el domicilio de ' . $paquete->codigo)->sole();
        $this->assertSame(['Estaba: Esperando pago', 'Por qué: El cliente eligió "Retiro en oficina" por WhatsApp'], $anotado->lineas());
    }

    public function test_de_vuelta_en_la_oficina_por_no_estaba_se_quita_sin_devolucion(): void
    {
        // Pagó, el repartidor fue y no lo encontró: el viaje se hizo, no hay nada que devolverle
        $paquete = $this->pagado(['domicilio_estado' => 'no_estaba', 'domicilio_comprobante_at' => now()]);

        $this->boton('OFICINA', $paquete)->assertOk();

        $paquete->refresh();
        $this->assertFalse($paquete->domicilio);
        $this->assertNull(DevolucionDomicilio::pendiente($paquete));
        $this->assertStringContainsString("Puede retirar su paquete {$paquete->codigo} en nuestra oficina", $this->respuesta());
    }

    public function test_si_no_termino_de_pedir_el_domicilio_una_ubicacion_despues_ya_no_es_un_pedido(): void
    {
        $paquete = $this->paquete();
        $this->boton('DOMICILIO', $paquete)->assertOk();
        $this->assertSame('esperando_ubicacion', $paquete->fresh()->domicilio_estado);

        $this->boton('OFICINA', $paquete)->assertOk();
        $this->assertNull($paquete->fresh()->domicilio_estado);

        // La ubicación que mande después no arma un domicilio
        $this->llega(['type' => 'location', 'location' => ['latitude' => -17.38, 'longitude' => -66.15]])->assertOk();
        $paquete->refresh();
        $this->assertFalse((bool) $paquete->domicilio);
        $this->assertNull($paquete->domicilio_estado);
        $this->assertNull($paquete->domicilio_lat);
    }

    public function test_con_el_pago_por_confirmar_no_se_quita_solo(): void
    {
        $paquete = $this->paquete([], ['domicilio' => true, 'domicilio_estado' => 'solicitado', 'domicilio_lat' => -17.40, 'domicilio_lng' => -66.15]);
        CobroDomicilio::cobrar($paquete, 15);
        // Mandó el comprobante: puede haber pagado
        $paquete->forceFill(['domicilio_comprobante_at' => now()])->save();

        Carbon::setTestNow('2026-11-17 10:30:00');
        $this->boton('OFICINA', $paquete)->assertOk();

        $paquete->refresh();
        $this->assertTrue($paquete->domicilio);
        $this->assertSame('esperando_pago', $paquete->domicilio_estado);
        $this->assertSame(
            "Estamos revisando su pago del paquete {$paquete->codigo}. Le escribimos por aquí para coordinar que lo recoja en nuestra oficina.",
            $this->respuesta(),
        );
        $this->assertSame('El cliente pidió recogerlo en la oficina (a las 10:30): confírmalo con él antes de enviarlo.', DevolucionDomicilio::aviso($paquete));

        // Si después pide el domicilio otra vez, el aviso ya no vale
        $paquete->forceFill(['domicilio_estado' => 'vencido', 'domicilio_comprobante_at' => null])->save();
        $this->boton('DOMICILIO', $paquete)->assertOk();
        $this->assertNull($paquete->fresh()->domicilio_pide_oficina_at);
    }

    public function test_quiero_domicilio_despues_de_pasarlo_a_la_oficina_no_lo_rehace_solo(): void
    {
        $paquete = $this->pagado();
        $this->toca('RECOJO:' . $paquete->id)->assertOk();

        $this->boton('DOMICILIO', $paquete)->assertOk();
        $this->assertSame(
            "Su paquete {$paquete->codigo} quedó para recoger en nuestra oficina. Si prefiere que se lo llevemos, escríbanos por aquí y lo coordinamos.",
            $this->respuesta(),
        );
        // "No, tráiganmelo" de la pregunta de antes: lo mismo
        $enviados = WhatsappMensaje::where('direccion', 'saliente')->count();
        $this->toca('LLEVAR:' . $paquete->id)->assertOk();
        $this->assertSame($enviados + 1, WhatsappMensaje::where('direccion', 'saliente')->count());
        $this->assertStringContainsString('quedó para recoger en nuestra oficina', $this->respuesta());

        $paquete->refresh();
        $this->assertFalse($paquete->domicilio);
        $this->assertNull($paquete->domicilio_estado, 'no se pide la ubicación de nuevo');
        $this->assertSame(15.0, DevolucionDomicilio::pendiente($paquete));
    }

    public function test_el_boton_con_el_paquete_de_otro_cliente_no_hace_nada(): void
    {
        $ajeno = $this->pagado();
        $ajeno->forceFill(['destinatario_telefono' => '+59170000002'])->save();

        $this->toca('RECOJO:' . $ajeno->id)->assertOk();
        $this->toca('LLEVAR:' . $ajeno->id)->assertOk();

        $this->assertTrue($ajeno->fresh()->domicilio);
        $this->assertNull($ajeno->fresh()->devolucion_pedida_at);
        $this->assertSame(0, WhatsappMensaje::where('direccion', 'saliente')->count());
    }

    /* ---------- En la oficina: la devolución al entregarlo ---------- */

    public function test_al_entregarlo_en_la_oficina_se_le_devuelve_el_domicilio(): void
    {
        $paquete = $this->pagado();
        DevolucionDomicilio::pasarAOficina($paquete, 'Prueba');

        $this->actingAs($cajero = $this->usuario('cajero'));
        Carbon::setTestNow('2026-11-18 11:00:00');

        $pantalla = $this->entregar($paquete)
            ->assertSee('Devolverle el domicilio')
            ->assertSee('lo pidió el 17 de noviembre a las 10:00')
            ->assertSee('Ya le devolví Bs. 15.00')
            ->set('telefonoVerificacion', '70000001');

        // El almacenaje ya lo pagó con el domicilio: no se cobra nada, se devuelven Bs 15
        $this->assertSame(0.0, $pantalla->instance()->cobro['total']);
        $this->assertSame(15.0, $pantalla->instance()->cobro['devolucion']);

        // Sin marcar la devolución, no se entrega
        $pantalla->call('confirmarEntrega')->assertNotified('Devuélvele Bs 15.00 del domicilio y márcalo antes de entregar');
        $this->assertSame('pendiente', $paquete->fresh()->estado);

        $pantalla->set('devolucionConfirmada', true)->call('confirmarEntrega');

        $paquete->refresh();
        $this->assertSame('entregado', $paquete->estado);
        $this->assertTrue($paquete->devolucion_at->eq(now()));
        $this->assertNull(DevolucionDomicilio::pendiente($paquete));

        // En la caja: sale como "Domicilio" en negativo, con quien la devolvió
        $devolucion = Movimiento::where('monto', '<', 0)->sole();
        $this->assertSame('domicilio', $devolucion->tipo);
        $this->assertSame('-15.00', (string) $devolucion->monto);
        $this->assertSame('efectivo', $devolucion->metodo);
        $this->assertSame('Devolución del domicilio: lo recogió en la oficina', $devolucion->concepto);
        $this->assertSame($cajero->id, $devolucion->user_id);
        $this->assertSame(0.0, round((float) Movimiento::where('tipo', 'domicilio')->sum('monto'), 2), 'lo cobrado por domicilios vuelve a cero');

        // El cierre: entraron Bs 18 por QR y salieron Bs 15 del cajón
        $cierre = CierreCaja::calcular(0, (int) Movimiento::max('id'), 100, 85, 0);
        $this->assertSame(-15.0, $cierre['efectivo_cobrado']);
        $this->assertSame(85.0, $cierre['efectivo_esperado']);
        $this->assertSame(18.0, $cierre['qr_esperado']);

        $anotado = Bitacora::where('descripcion', 'Devolvió el domicilio de ' . $paquete->codigo)->sole();
        $this->assertSame(['Monto: Bs 15', 'Cómo: Efectivo'], $anotado->lineas());
        $this->assertSame(
            'Se le devolvieron Bs 15 el 18 de noviembre a las 11:00. Había pedido recogerlo en la oficina el 17 de noviembre a las 10:00.',
            DevolucionDomicilio::resumen($paquete),
        );
    }

    public function test_la_devolucion_por_transferencia_sale_de_la_cuenta(): void
    {
        $paquete = $this->pagado();
        DevolucionDomicilio::pasarAOficina($paquete, 'Prueba');
        $this->actingAs($this->usuario('cajero'));

        // Marcada en un paquete, la devolución no queda marcada para el siguiente
        $this->entregar($paquete)
            ->set('devolucionConfirmada', true)
            ->set('metodoDevolucion', 'qr')
            ->call('seleccionar', $this->paquete(['destinatario_nombre' => 'Otro cliente'])->id)
            ->assertSet('devolucionConfirmada', false)
            ->assertSet('metodoDevolucion', 'efectivo');

        // Un método que no es de la pantalla no se acepta
        $this->entregar($paquete)
            ->set('telefonoVerificacion', '70000001')
            ->set('metodoDevolucion', 'tarjeta')
            ->set('devolucionConfirmada', true)
            ->call('confirmarEntrega')
            ->assertNotified('Elige cómo le devuelves el domicilio: efectivo o transferencia');
        $this->assertSame('pendiente', $paquete->fresh()->estado);

        $this->entregar($paquete)
            ->set('telefonoVerificacion', '70000001')
            ->set('metodoDevolucion', 'qr')
            ->set('devolucionConfirmada', true)
            ->call('confirmarEntrega');

        $this->assertSame('entregado', $paquete->fresh()->estado);
        $this->assertSame('qr', Movimiento::where('monto', '<', 0)->sole()->metodo);
        $this->assertSame(['Monto: Bs 15', 'Cómo: Transferencia'], Bitacora::where('descripcion', 'like', 'Devolvió%')->sole()->lineas());
    }

    public function test_si_otra_persona_lo_cambia_justo_al_entregar_no_se_devuelve_nada(): void
    {
        $paquete = $this->pagado();
        DevolucionDomicilio::pasarAOficina($paquete, 'Prueba');
        $this->actingAs($this->usuario('cajero'));

        $pantalla = $this->entregar($paquete)
            ->set('telefonoVerificacion', '70000001')
            ->set('devolucionConfirmada', true);

        // Justo cuando empieza a guardar la entrega, otra persona lo vuelve a domicilio (Paquetes → "Volver a domicilio")
        $una = true;
        Event::listen(TransactionBeginning::class, function () use ($paquete, &$una) {
            if ($una) {
                $una = false;
                DB::table('packages')->where('id', $paquete->id)->update([
                    'domicilio' => true, 'domicilio_estado' => 'programado', 'devolucion_monto' => null, 'devolucion_pedida_at' => null,
                ]);
            }
        });

        $pantalla->call('confirmarEntrega')->assertNotified('El paquete cambió mientras lo tenías abierto');

        $this->assertFalse($una, 'la entrega se guarda en una transacción');
        $this->assertSame('pendiente', $paquete->fresh()->estado);
        $this->assertSame(0, Movimiento::where('monto', '<', 0)->count(), 'no sale plata que ya no hay que devolver');
    }

    public function test_si_vuelve_mas_tarde_paga_solo_el_almacenaje_que_falta(): void
    {
        $paquete = $this->pagado();
        DevolucionDomicilio::pasarAOficina($paquete, 'Prueba');
        $this->actingAs($this->usuario('cajero'));

        // Pagó un período (Bs 3). A los 9 días van dos: le toca Bs 3 más, y se le devuelven los Bs 15
        Carbon::setTestNow('2026-11-26 10:00:00');
        $pantalla = $this->entregar($paquete);
        $this->assertSame(3.0, $pantalla->instance()->cobro['total']);
        $this->assertSame(15.0, $pantalla->instance()->cobro['devolucion']);

        $pantalla->set('telefonoVerificacion', '70000001')
            ->set('cobroConfirmado', true)
            ->set('devolucionConfirmada', true)
            ->call('confirmarEntrega')
            ->assertNotified('Paquete entregado correctamente');

        $this->assertSame('entregado', $paquete->fresh()->estado);
        $hoy = Movimiento::whereDate('fecha', '2026-11-26')->orderBy('id')->get();
        $this->assertSame([['recargo', '3.00'], ['domicilio', '-15.00']], $hoy->map(fn ($m) => [$m->tipo, (string) $m->monto])->all());
    }

    public function test_caja_lo_pasa_a_la_oficina_si_el_cliente_viene_a_recogerlo(): void
    {
        $paquete = $this->pagado();
        $this->actingAs($this->usuario('cajero'));

        // Caja no entrega domicilios: con uno pagado le dice cómo pasarlo a la oficina, y tiene el botón
        $pantalla = $this->entregar($paquete)
            ->assertSeeHtml('wire:click="recogeEnOficina"')
            ->assertSee('toca "Lo recoge en la oficina": al entregarlo le devuelves el domicilio')
            ->call('recogeEnOficina')
            ->assertNotified('Queda para retirar en la oficina');

        $paquete->refresh();
        $this->assertFalse($paquete->domicilio);
        $this->assertSame(15.0, DevolucionDomicilio::pendiente($paquete));
        $this->assertSame(['A devolver al entregarlo: Bs 15', 'Desde: Entregar paquete'], Bitacora::where('descripcion', 'like', 'Pasó a retiro%')->sole()->lineas());

        // Y en la misma pantalla ya se puede entregar, con la devolución
        $pantalla->assertSee('Devolverle el domicilio')
            ->set('telefonoVerificacion', '70000001')
            ->set('devolucionConfirmada', true)
            ->call('confirmarEntrega');
        $this->assertSame('entregado', $paquete->fresh()->estado);
        $this->assertSame('-15.00', (string) Movimiento::where('monto', '<', 0)->sole()->monto);
    }

    public function test_el_repartidor_no_lo_pasa_a_la_oficina_y_en_camino_no_se_puede(): void
    {
        $repartidor = $this->usuario('repartidor');
        $paquete = $this->pagado(['domicilio_repartidor_id' => $repartidor->id]);

        // El repartidor no cobra: aunque llame al método desde la consola del navegador
        $this->actingAs($repartidor);
        $this->entregar($paquete)->assertDontSeeHtml('wire:click="recogeEnOficina"')->call('recogeEnOficina');
        $this->assertTrue($paquete->fresh()->domicilio);

        // Ya en camino, tampoco caja
        $paquete->forceFill(['domicilio_estado' => 'en_ruta'])->save();
        $this->actingAs($this->usuario('cajero'));
        $this->entregar($paquete)
            ->assertDontSeeHtml('wire:click="recogeEnOficina"')
            ->call('recogeEnOficina')
            ->assertNotified('Este domicilio ya no se puede pasar a la oficina');
        $this->assertTrue($paquete->fresh()->domicilio);
        $this->assertFalse(DevolucionDomicilio::pasarAOficina($paquete->fresh(), 'Prueba'));
    }

    /* ---------- En Paquetes ---------- */

    public function test_retiro_en_oficina_dice_cuanto_devolverle_y_se_puede_volver_a_domicilio(): void
    {
        $paquete = $this->pagado();
        $otro = $this->paquete(['destinatario_nombre' => 'Otro cliente']);
        DevolucionDomicilio::pasarAOficina($paquete, 'Prueba');
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(PaquetesEnOficina::class)
            ->assertSee('Devolverle Bs 15')
            ->assertTableActionVisible('volver_domicilio', $paquete)
            ->assertTableActionHidden('volver_domicilio', $otro)
            ->callTableAction('volver_domicilio', $paquete)
            ->assertNotified('Volvió a domicilio');

        // Vuelve al mapa ya pagado, "Por entregar", sin día ni repartidor: nada que devolver
        $paquete->refresh();
        $this->assertTrue($paquete->domicilio);
        $this->assertSame('programado', $paquete->domicilio_estado);
        $this->assertNull($paquete->domicilio_fecha);
        $this->assertTrue(CobroDomicilio::pagado($paquete));
        $this->assertNull($paquete->devolucion_pedida_at);
        $this->assertNull(DevolucionDomicilio::pendiente($paquete));
        $this->assertSame(['Queda: Por entregar, ya pagado, sin día ni repartidor'], Bitacora::where('descripcion', 'Volvió a domicilio el paquete ' . $paquete->codigo)->sole()->lineas());

        Livewire::test(MapaDomicilios::class)
            ->call('cargar', now()->toDateString(), null)
            ->assertReturned(fn ($datos) => collect($datos)->contains('id', $paquete->id));

        // Ya en el mapa, la acción no se ofrece, y llamada igual no hace nada
        $this->assertFalse(DevolucionDomicilio::volverADomicilio($paquete));
    }

    public function test_el_detalle_del_paquete_cuenta_la_devolucion(): void
    {
        $paquete = $this->pagado();
        $this->assertNull(DevolucionDomicilio::resumen($paquete));

        DevolucionDomicilio::pasarAOficina($paquete, 'Prueba');

        $this->assertSame(
            'Devolverle Bs 15 al entregarlo. Pidió recogerlo en la oficina el 17 de noviembre a las 10:00.',
            DevolucionDomicilio::resumen($paquete),
        );
    }
}
