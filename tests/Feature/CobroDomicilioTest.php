<?php

namespace Tests\Feature;

use App\Models\Movimiento;
use App\Models\Package;
use App\Services\CobroDomicilio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * El cobro del domicilio por QR: el monto, el plazo interno de 24 horas, el aviso a las 23,
 * la confirmación del pago (que entra a la caja una sola vez) y quitar el domicilio.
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
}
