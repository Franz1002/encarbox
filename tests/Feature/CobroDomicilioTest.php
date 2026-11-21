<?php

namespace Tests\Feature;

use App\Filament\Pages\MapaDomicilios;
use App\Filament\Pages\MiRuta;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Services\CobroDomicilio;
use App\Services\QrCobro;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El cobro del domicilio por QR: el monto, el plazo interno de 24 horas, el aviso a las 23,
 * la confirmación del pago (que entra a la caja una sola vez) y quitar el domicilio.
 * Y lo que la ficha del Mapa de domicilios dice del envío del cobro: si el sistema se lo puede enviar al cliente
 * por su cuenta o, si no, por qué (21 de noviembre: antes se sabía recién al tocar "Enviar cobro").
 */
class CobroDomicilioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Un martes a media mañana: el siguiente día hábil es el miércoles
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
        return $this->paquete([], $columnas + [
            'domicilio' => true,
            'domicilio_estado' => 'solicitado',
            'domicilio_lat' => -17.40,
            'domicilio_lng' => -66.15,
        ]);
    }

    public function test_cobrar_fija_el_monto_y_abre_el_plazo(): void
    {
        $paquete = $this->pedido();

        $this->assertSame(['domicilio' => 15.0, 'almacenaje' => 3.0, 'total' => 18.0], CobroDomicilio::cobrar($paquete, 15));

        $paquete->refresh();
        $this->assertSame('esperando_pago', $paquete->domicilio_estado);
        $this->assertTrue(Carbon::parse($paquete->domicilio_vence_at)->eq(now()->addHours(24)));
        $this->assertSame(18.0, CobroDomicilio::total($paquete));
    }

    public function test_el_almacenaje_se_cuenta_hasta_el_dia_de_la_entrega(): void
    {
        // Ingresó hace 7 días: hoy es un período, pero mañana (el día de entrega) ya son 8 días y dos períodos
        $paquete = $this->pedido(['created_at' => now()->subDays(7)]);

        $this->assertSame(['domicilio' => 20.0, 'almacenaje' => 6.0, 'total' => 26.0], CobroDomicilio::cobrar($paquete, 20));
    }

    public function test_avisa_a_las_23_horas_y_vence_a_las_24(): void
    {
        $paquete = $this->pedido();
        CobroDomicilio::cobrar($paquete, 15);

        Carbon::setTestNow(now()->addHours(22));
        $this->assertNull(CobroDomicilio::alerta($paquete->fresh()));

        Carbon::setTestNow(now()->addHour());
        $this->assertSame('por_vencer', CobroDomicilio::alerta($paquete->fresh()));
        $this->assertSame(1, CobroDomicilio::cuantosEnAlerta());

        Carbon::setTestNow(now()->addMinutes(61));
        $this->assertSame('vencido', CobroDomicilio::alerta($paquete->fresh()));
        $this->assertSame(1, CobroDomicilio::vencer());
        $this->assertSame('vencido', $paquete->fresh()->domicilio_estado);
    }

    public function test_si_el_cliente_ya_mando_el_comprobante_no_hay_aviso(): void
    {
        $paquete = $this->pedido();
        CobroDomicilio::cobrar($paquete, 15);
        $paquete->forceFill(['domicilio_comprobante_at' => now()])->save();

        Carbon::setTestNow(now()->addHours(23));

        $this->assertNull(CobroDomicilio::alerta($paquete->fresh()));
    }

    public function test_confirmar_el_pago_lo_anota_en_la_caja_una_sola_vez(): void
    {
        $this->actingAs($cajero = $this->usuario('cajero'));
        $paquete = $this->pedido();
        CobroDomicilio::cobrar($paquete, 15);

        $this->assertTrue(CobroDomicilio::confirmarPago($paquete->fresh(), now()->addDay(), 'Comprobante 123'));

        $paquete->refresh();
        $this->assertSame('programado', $paquete->domicilio_estado);
        $this->assertSame('2026-11-18', $paquete->domicilio_fecha->toDateString());
        $this->assertSame(3.0, (float) $paquete->almacenaje_pagado);
        $this->assertTrue(CobroDomicilio::pagado($paquete));

        $caja = Movimiento::orderBy('id')->get();
        $this->assertSame(['registro', 'domicilio'], $caja->pluck('tipo')->all());
        $this->assertSame(['3.00', '15.00'], $caja->pluck('monto')->map(fn ($m) => (string) $m)->all());
        $this->assertSame(['qr', 'qr'], $caja->pluck('metodo')->all());
        $this->assertSame($cajero->id, $caja->first()->user_id);

        // Un segundo clic (o dos personas a la vez) no lo anota otra vez
        $this->assertFalse(CobroDomicilio::confirmarPago($paquete->fresh(), now()->addDay()));
        $this->assertSame(2, Movimiento::count());
    }

    public function test_un_pago_que_llego_tarde_se_puede_confirmar(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->pedido();
        CobroDomicilio::cobrar($paquete, 15);

        Carbon::setTestNow(now()->addHours(30));
        CobroDomicilio::vencer();

        $this->assertTrue(CobroDomicilio::confirmarPago($paquete->fresh(), now()->addDay()));
        $this->assertSame('programado', $paquete->fresh()->domicilio_estado);
    }

    public function test_quitar_el_domicilio_lo_deja_para_retirar_en_la_oficina(): void
    {
        $paquete = $this->pedido();

        $this->assertTrue(CobroDomicilio::quitar($paquete));

        $paquete->refresh();
        $this->assertFalse($paquete->domicilio);
        $this->assertNull($paquete->domicilio_estado);
    }

    public function test_un_domicilio_pagado_no_se_quita_ni_se_vuelve_a_cobrar(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->pedido();
        CobroDomicilio::cobrar($paquete, 15);
        CobroDomicilio::confirmarPago($paquete->fresh(), now()->addDay());

        $this->assertFalse(CobroDomicilio::puedeQuitar($paquete->fresh()));
        $this->assertFalse(CobroDomicilio::quitar($paquete->fresh()));
        $this->assertNull(CobroDomicilio::cobrar($paquete->fresh(), 99));
        $this->assertSame('15.00', (string) $paquete->fresh()->domicilio_monto);
    }

    public function test_un_paquete_entregado_no_se_cobra(): void
    {
        $paquete = $this->pedido();
        $paquete->update(['estado' => 'entregado']);

        $this->assertNull(CobroDomicilio::cobrar($paquete->fresh(), 15));
    }

    // ── el envío del cobro, en la ficha del Mapa de domicilios ───────────────────────────────

    /** Lo que la ficha del mapa sabe de un paquete, para quien está en la sesión. */
    private function ficha(Package $paquete): array
    {
        $datos = null;

        Livewire::test(MapaDomicilios::class)
            ->call('cargar', now()->toDateString(), null)
            ->assertReturned(function (array $todos) use (&$datos, $paquete): bool {
                $datos = collect($todos)->firstWhere('id', $paquete->id);

                return $datos !== null;
            });

        return $datos;
    }

    /** Un cobro que espera el pago, con el envío automático encendido y el QR de cobro subido. */
    private function cobroPorEnviar(): Package
    {
        Storage::fake('local');
        config(['encarbox.whatsapp_api_enabled' => true]);
        $this->actingAs($this->usuario('cajero'));
        QrCobro::guardar(UploadedFile::fake()->image('qr.png', 400, 400));

        $paquete = $this->pedido();
        $this->assertNotNull(CobroDomicilio::cobrar($paquete, 15));

        return $paquete->fresh();
    }

    /** El cliente escribió por WhatsApp hace $horas horas. */
    private function elClienteEscribio(int $horas): void
    {
        WhatsappMensaje::create([
            'wamid' => 'wamid.prueba.' . $horas,
            'direccion' => 'entrante',
            'telefono' => '59170000001',
            'tipo' => 'text',
            'contenido' => 'Hola',
            'estado' => 'recibido',
        ])->forceFill(['created_at' => now()->subHours($horas)])->save();
    }

    public function test_si_el_sistema_puede_enviar_el_cobro_la_ficha_lo_ofrece(): void
    {
        $paquete = $this->cobroPorEnviar();
        $this->elClienteEscribio(2);

        $ficha = $this->ficha($paquete);

        $this->assertTrue($ficha['cobro_auto']);
        $this->assertNull($ficha['cobro_auto_falta']);
        // Y a mano, por si acaso
        $this->assertStringStartsWith('https://wa.me/59170000001?text=', $ficha['cobro_whatsapp']);
    }

    public function test_si_el_cliente_no_escribio_en_24_horas_la_ficha_lo_dice_y_no_ofrece_enviarlo(): void
    {
        // WhatsApp solo deja escribirle a quien escribió en las últimas 24 horas
        $paquete = $this->cobroPorEnviar();
        $this->elClienteEscribio(25);

        $ficha = $this->ficha($paquete);

        $this->assertFalse($ficha['cobro_auto']);
        $this->assertSame(
            'El cliente no escribió a este WhatsApp en las últimas 24 horas. El sistema no puede enviarle el cobro: envíaselo a mano.',
            $ficha['cobro_auto_falta'],
        );
        $this->assertNotNull($ficha['cobro_whatsapp']);

        // Y si alguien lo pide igual (con la ficha vieja a la vista), no sale y lo explica
        Livewire::test(MapaDomicilios::class)
            ->call('enviarCobro', $paquete->id)
            ->assertReturned(false)
            ->assertNotified('No se pudo enviar el cobro');
    }

    public function test_con_el_cobro_ya_enviado_dice_que_no_puede_enviarlo_otra_vez(): void
    {
        // Lo de todos los días: el cliente escribió, se le cobró y el sistema le mandó el QR. Al otro día ya no
        // puede escribirle. No falta enviarle nada: lo que no se puede es mandárselo de nuevo
        $paquete = $this->cobroPorEnviar();
        $this->elClienteEscribio(1);
        $this->assertTrue(CobroDomicilio::registrarEnvio($paquete, 'wamid.cobro.1'));

        $ficha = $this->ficha($paquete);
        $this->assertTrue($ficha['cobro_auto'], 'Con el cliente recién escrito, se puede reenviar');
        $this->assertTrue($ficha['cobro_enviado']);
        $this->assertNull($ficha['cobro_auto_falta']);

        Carbon::setTestNow(now()->addHours(23)->addMinutes(30));
        $ficha = $this->ficha($paquete);

        $this->assertFalse($ficha['cobro_auto']);
        $this->assertTrue($ficha['cobro_enviado']);
        $this->assertSame(
            'El cliente no escribió a este WhatsApp en las últimas 24 horas. El sistema no puede enviárselo otra vez: si hace falta, envíaselo a mano.',
            $ficha['cobro_auto_falta'],
        );
        $this->assertNotNull($ficha['cobro_whatsapp']);
    }

    public function test_si_el_cliente_pidio_la_baja_la_ficha_lo_dice(): void
    {
        $paquete = $this->cobroPorEnviar();
        $this->elClienteEscribio(1);
        WhatsappBaja::create(['telefono' => '59170000001', 'origen' => 'boton']);

        $ficha = $this->ficha($paquete);

        $this->assertFalse($ficha['cobro_auto']);
        $this->assertSame(
            'El cliente pidió no recibir mensajes por este WhatsApp. El sistema no puede enviarle el cobro: envíaselo a mano.',
            $ficha['cobro_auto_falta'],
        );
    }

    public function test_sin_el_qr_de_cobro_no_hay_que_enviar_ni_a_mano(): void
    {
        $paquete = $this->cobroPorEnviar();
        $this->elClienteEscribio(1);
        Storage::disk('local')->delete(QrCobro::datos()['archivo']);

        $ficha = $this->ficha($paquete);

        $this->assertFalse($ficha['cobro_auto']);
        // Sin QR no hay nada que mandarle: no dice "envíaselo a mano"
        $this->assertSame('Falta subir el QR de cobro. El sistema no puede enviarle el cobro.', $ficha['cobro_auto_falta']);
    }

    public function test_con_el_envio_automatico_apagado_la_ficha_no_habla_del_sistema(): void
    {
        // Sin la API de WhatsApp (la laptop, la PC de la oficina): el cobro se manda a mano, como siempre
        $paquete = $this->cobroPorEnviar();
        config(['encarbox.whatsapp_api_enabled' => false]);

        $ficha = $this->ficha($paquete);

        $this->assertFalse($ficha['cobro_auto']);
        $this->assertNull($ficha['cobro_auto_falta']);
        $this->assertNotNull($ficha['cobro_whatsapp']);
    }

    public function test_a_quien_no_cobra_la_ficha_no_le_dice_nada_del_envio(): void
    {
        // El repartidor ve en Mi ruta el paquete que le asignaron, pero cobrar es de la oficina
        $paquete = $this->cobroPorEnviar();
        $this->elClienteEscribio(25);
        $repartidor = $this->usuario('repartidor');
        $paquete->forceFill(['domicilio_repartidor_id' => $repartidor->id, 'domicilio_fecha' => now()->toDateString()])->save();
        $this->actingAs($repartidor);

        $ficha = null;
        Livewire::test(MiRuta::class)
            ->call('misDomicilios')
            ->assertReturned(function ($todos) use (&$ficha, $paquete): bool {
                $ficha = collect($todos)->firstWhere('id', $paquete->id);

                return true;
            });

        $this->assertNotNull($ficha, 'El paquete asignado no aparece en Mi ruta');
        $this->assertFalse($ficha['cobro_auto']);
        $this->assertNull($ficha['cobro_auto_falta']);
        $this->assertNull($ficha['cobro_whatsapp']);
    }
}
