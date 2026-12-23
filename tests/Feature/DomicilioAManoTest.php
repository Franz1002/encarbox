<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Services\CobroDomicilio;
use App\Services\DomicilioAMano;
use App\Services\WhatsApp\CobroWhatsapp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Enviar un paquete a domicilio a mano (23 de diciembre, a pedido de Franz): el personal pone la ubicación y el costo
 * desde el sistema, sin que el cliente lo pida otra vez por WhatsApp. Reusa MarcarUbicacion y CobroDomicilio.
 */
class DomicilioAManoTest extends TestCase
{
    use RefreshDatabase;

    private function suyo(array $datos = []): Package
    {
        return $this->paquete($datos + ['destinatario_telefono' => '+59170000001', 'costo_almacenaje' => 3]);
    }

    public function test_solo_se_puede_con_un_paquete_que_espera_y_tiene_celular(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $this->assertTrue(DomicilioAMano::sePuede($this->suyo()));
        $this->assertFalse(DomicilioAMano::sePuede($this->suyo(['estado' => 'entregado'])));
        $this->assertFalse(DomicilioAMano::sePuede($this->suyo(['domicilio' => true, 'domicilio_estado' => 'esperando_pago'])));

        // El repartidor no cobra, así que no puede
        $this->actingAs($this->usuario('repartidor'));
        $this->assertFalse(DomicilioAMano::sePuede($this->suyo()));
    }

    public function test_para_pagar_en_la_puerta_arma_el_domicilio_sin_mandar_whatsapp(): void
    {
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);
        $p = $this->suyo();

        $r = DomicilioAMano::armar($p, -17.3935, -66.1570, 'Casa azul, portón negro', 20, 'puerta', $caja->id);

        $this->assertTrue($r['ok']);
        $this->assertSame('puerta', $r['estado']);

        $p->refresh();
        $this->assertTrue((bool) $p->domicilio);
        $this->assertSame('esperando_pago', $p->domicilio_estado);
        $this->assertEquals(20.0, (float) $p->domicilio_monto);
        $this->assertEquals(3.0, (float) $p->domicilio_almacenaje);
        $this->assertNotNull($p->domicilio_cobro_enviado_at);
        $this->assertTrue(CobroDomicilio::seCobraEnLaPuerta($p));
        $this->assertStringContainsString('Casa azul', (string) $p->domicilio_direccion);

        // Nada salió a Meta
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->assertDatabaseHas('bitacora', ['area' => 'cobros']);
    }

    public function test_con_qr_arma_el_domicilio_y_le_manda_el_cobro(): void
    {
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);
        $p = $this->suyo();

        $this->mock(CobroWhatsapp::class, fn ($m) => $m->shouldReceive('enviar')->once()->andReturn(['enviado' => true, 'motivo' => null]));

        $r = DomicilioAMano::armar($p, -17.3935, -66.1570, '', 18, 'qr', $caja->id);

        $this->assertSame('qr_enviado', $r['estado']);
        $p->refresh();
        $this->assertSame('esperando_pago', $p->domicilio_estado);
        $this->assertEquals(18.0, (float) $p->domicilio_monto);
    }

    public function test_un_paquete_que_no_se_puede_no_se_arma(): void
    {
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);
        $p = $this->suyo(['estado' => 'entregado']);

        $r = DomicilioAMano::armar($p, -17.3935, -66.1570, '', 20, 'puerta', $caja->id);
        $this->assertFalse($r['ok']);
        $this->assertFalse((bool) $p->fresh()->domicilio);
    }
}
