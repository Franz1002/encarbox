<?php

namespace Tests\Feature;

use App\Filament\Widgets\Resumen\IngresosStats;
use App\Models\Movimiento;
use App\Services\InformeCaja;
use App\Services\ResumenNegocio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El «Resumen del negocio» cuenta cada corrección (un ajuste de un paquete) en el día del cobro que corrige, no en el
 * día en que se hizo (25 de noviembre, a pedido de Franz). Ese día, la anulación de los cobros del registro borrado del
 * 24 y un cobro corregido de efectivo a QR dejaban «Hoy» en Bs -10, con el QR en negativo. El libro de caja, el cierre y
 * el informe del contador siguen con la fecha de verdad de cada ajuste.
 */
class ResumenNegocioTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function movimiento(string $fecha, string $tipo, string $metodo, float $monto, ?string $codigo): void
    {
        Movimiento::create([
            'fecha' => Carbon::parse($fecha),
            'tipo' => $tipo,
            'metodo' => $metodo,
            'monto' => $monto,
            'codigo' => $codigo,
            'concepto' => $tipo === 'ajuste' ? 'Ajuste de cobro' : 'Almacenaje',
        ]);
    }

    /** Lo que pasó el 24 y el 25 de noviembre en el hosting, con códigos inventados. */
    private function losDosDias(): void
    {
        // 24: el registro que después se borró, con sus cobros
        $this->movimiento('2026-11-24 18:45', 'registro', 'qr', 7, 'ENB-AAAA11');
        $this->movimiento('2026-11-24 18:54', 'registro', 'efectivo', 3, 'ENB-BBBB22');
        $this->movimiento('2026-11-24 18:59', 'registro', 'qr', 3, 'ENB-CCCC33');
        $this->movimiento('2026-11-24 18:59', 'domicilio', 'qr', 15, 'ENB-CCCC33');

        // 25 a la mañana: se anulan al borrar el registro
        $this->movimiento('2026-11-25 09:42', 'ajuste', 'qr', -7, 'ENB-AAAA11');
        $this->movimiento('2026-11-25 09:42', 'ajuste', 'efectivo', -3, 'ENB-BBBB22');
        $this->movimiento('2026-11-25 09:42', 'ajuste', 'qr', -3, 'ENB-CCCC33');
        $this->movimiento('2026-11-25 09:42', 'ajuste', 'qr', -15, 'ENB-CCCC33');

        // 25: los cobros del día, el primero anotado en efectivo aunque fue por QR
        $this->movimiento('2026-11-25 10:54', 'registro', 'efectivo', 3, 'ENB-DDDD01');
        $this->movimiento('2026-11-25 12:02', 'registro', 'qr', 3, 'ENB-DDDD02');
        $this->movimiento('2026-11-25 12:14', 'registro', 'qr', 3, 'ENB-DDDD03');
        $this->movimiento('2026-11-25 13:03', 'registro', 'efectivo', 3, 'ENB-DDDD04');
        $this->movimiento('2026-11-25 13:29', 'registro', 'efectivo', 3, 'ENB-DDDD05');
        $this->movimiento('2026-11-25 14:03', 'registro', 'qr', 3, 'ENB-DDDD06');

        // 25 a la tarde: la corrección con «Ajustar cobro»
        $this->movimiento('2026-11-25 14:30', 'ajuste', 'efectivo', -3, 'ENB-DDDD01');
        $this->movimiento('2026-11-25 14:31', 'ajuste', 'qr', 3, 'ENB-DDDD01');
    }

    public function test_cada_correccion_cuenta_en_el_dia_del_cobro(): void
    {
        $this->losDosDias();

        $hoy = ResumenNegocio::ingresos(Carbon::parse('2026-11-25'), Carbon::parse('2026-11-25'));
        $this->assertSame(18.0, $hoy['total']);
        $this->assertSame(6.0, $hoy['efectivo']);
        $this->assertSame(12.0, $hoy['qr']);
        $this->assertSame(0.0, $hoy['ajuste']);

        // El 24 queda en cero: lo cobrado y su anulación, en el mismo día
        $ayer = ResumenNegocio::ingresos(Carbon::parse('2026-11-24'), Carbon::parse('2026-11-24'));
        $this->assertSame([0.0, 0.0, 0.0, -28.0], [$ayer['total'], $ayer['efectivo'], $ayer['qr'], $ayer['ajuste']]);

        // Los dos días juntos dan lo mismo que el libro
        $this->assertSame(18.0, ResumenNegocio::ingresos(Carbon::parse('2026-11-24'), Carbon::parse('2026-11-25'))['total']);
    }

    public function test_el_grafico_por_dia_lleva_la_correccion_al_dia_del_cobro(): void
    {
        $this->losDosDias();

        $porDia = ResumenNegocio::ingresosPorDia(Carbon::parse('2026-11-24'), Carbon::parse('2026-11-25'));
        $suma = fn (string $dia, string $tipo): float => (float) $porDia->get($dia)->where('tipo', $tipo)->sum('total');

        $this->assertSame(-28.0, $suma('2026-11-24', 'ajuste'));
        $this->assertSame(13.0, $suma('2026-11-24', 'registro'));
        $this->assertSame(0.0, $suma('2026-11-25', 'ajuste'));
        $this->assertSame(18.0, $suma('2026-11-25', 'registro'));
    }

    public function test_un_ajuste_sin_cobro_antes_cuenta_en_su_dia(): void
    {
        // Sin código, o con un paquete que no tenía cobros antes: no hay a qué día llevarlo
        $this->movimiento('2026-11-25 11:00', 'ajuste', 'efectivo', 5, null);
        $this->movimiento('2026-11-25 11:05', 'ajuste', 'qr', 2, 'ENB-EEEE01');
        // Un cobro del mismo paquete que llegó después del ajuste no lo mueve
        $this->movimiento('2026-11-26 09:00', 'registro', 'qr', 3, 'ENB-EEEE01');

        $hoy = ResumenNegocio::ingresos(Carbon::parse('2026-11-25'), Carbon::parse('2026-11-25'));
        $this->assertSame([7.0, 5.0, 2.0], [$hoy['total'], $hoy['efectivo'], $hoy['qr']]);
    }

    public function test_el_libro_y_el_informe_siguen_con_la_fecha_de_cada_ajuste(): void
    {
        $this->losDosDias();

        $informe = InformeCaja::generar('2026-11-25', '2026-11-25');
        $this->assertSame(-10.0, $informe['totales']['total']);
        $this->assertSame(3.0, $informe['totales']['efectivo']);
        $this->assertSame(-13.0, $informe['totales']['qr']);
    }

    public function test_el_resumen_de_hoy_lo_muestra(): void
    {
        Carbon::setTestNow('2026-11-25 15:00');
        $this->losDosDias();
        $this->actingAs($this->usuario('admin'));

        Livewire::test(IngresosStats::class, ['filters' => ['periodo' => 'hoy']])
            ->assertSee('Bs 18.00')
            ->assertSee('Bs 6.00')
            ->assertSee('Bs 12.00')
            ->assertDontSee('Bs -10.00');
    }
}
