<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Models\Movimiento;
use App\Models\Package;
use App\Services\CobroDomicilio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El paro del transporte (3 de diciembre de 2026, a pedido de Franz): hasta el sábado 5 de diciembre, el almacenaje es
 * una sola tarifa para todos los paquetes, también el que se suma a un domicilio. Desde el domingo 6, la cuenta de
 * siempre, desde el día del registro (encarbox.almacenaje_una_tarifa_hasta).
 */
class AlmacenajeParoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['encarbox.almacenaje_una_tarifa_hasta' => '2026-12-05']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un paquete registrado ese día, de Bs 3. */
    private function registradoEl(string $dia): Package
    {
        Carbon::setTestNow($dia . ' 10:00:00');
        $paquete = $this->paquete();
        Carbon::setTestNow();

        return $paquete;
    }

    public function test_hasta_el_sabado_se_cobra_una_sola_tarifa(): void
    {
        $ocho = $this->registradoEl('2026-11-25');
        $quince = $this->registradoEl('2026-11-19');

        Carbon::setTestNow('2026-12-03 11:00:00');
        $this->assertSame(1, $ocho->periodosAlmacenaje());
        $this->assertSame(3.0, $ocho->almacenajeTotal());
        $this->assertSame(0.0, $ocho->recargoPendiente());
        $this->assertTrue($ocho->unaTarifaPorElParo());
        $this->assertSame(3.0, $quince->almacenajeTotal());

        // El sábado a la hora del cierre, todavía
        Carbon::setTestNow('2026-12-05 16:59:00');
        $this->assertSame(3.0, $quince->almacenajeTotal());

        // Uno nuevo no dice nada del paro: paga lo de siempre
        $nuevo = $this->registradoEl('2026-12-01');
        Carbon::setTestNow('2026-12-03 11:00:00');
        $this->assertSame(3.0, $nuevo->almacenajeTotal());
        $this->assertFalse($nuevo->unaTarifaPorElParo());
    }

    public function test_desde_el_domingo_vuelve_la_cuenta_de_siempre(): void
    {
        $paquete = $this->registradoEl('2026-11-25');

        Carbon::setTestNow('2026-12-06 09:00:00');
        $this->assertSame(2, $paquete->periodosAlmacenaje());
        $this->assertSame(6.0, $paquete->almacenajeTotal());
        $this->assertFalse($paquete->unaTarifaPorElParo());

        // Sin tope, la de siempre también en esos días
        config(['encarbox.almacenaje_una_tarifa_hasta' => null]);
        Carbon::setTestNow('2026-12-03 11:00:00');
        $this->assertSame(6.0, $paquete->almacenajeTotal());
    }

    public function test_el_domicilio_cuenta_el_dia_de_la_entrega(): void
    {
        $paquete = $this->registradoEl('2026-11-25');

        $this->assertSame(3.0, CobroDomicilio::almacenajeAl($paquete, Carbon::parse('2026-12-05')));
        $this->assertSame(6.0, CobroDomicilio::almacenajeAl($paquete, Carbon::parse('2026-12-07')));
    }

    public function test_entregar_en_la_oficina_cobra_una_tarifa_y_lo_dice(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->registradoEl('2026-11-25');
        Carbon::setTestNow('2026-12-03 11:00:00');

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->assertSee('Lleva 8 días, pero por el paro se cobra una sola tarifa hasta el 5 de diciembre.')
            ->set('telefonoVerificacion', '70000001')
            ->set('cobroConfirmado', true)
            ->call('confirmarEntrega');

        $this->assertSame('entregado', $paquete->fresh()->estado);
        $this->assertSame(3.0, (float) Movimiento::sum('monto'));
        $this->assertSame(0, Movimiento::where('tipo', 'recargo')->count());

        // Ya entregado, sigue en una tarifa aunque pasen los días
        Carbon::setTestNow('2026-12-10 11:00:00');
        $this->assertSame(1, $paquete->fresh()->periodosAlmacenaje());
    }
}
