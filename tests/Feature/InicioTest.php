<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\MiRuta;
use App\Filament\Widgets\Resumen\AtencionWidget;
use App\Filament\Widgets\Resumen\HoyEnLaOficina;
use App\Filament\Widgets\Resumen\IngresosStats;
use App\Filament\Widgets\Resumen\OperacionStats;
use App\Filament\Widgets\Resumen\RankingUsuariosWidget;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Inicio, el «Resumen del negocio». Desde el 2 de diciembre, a pedido de Franz, administradores y caja ven lo mismo:
 * arriba «Hoy en la oficina» (lo de hoy entre todos, en lugar de «Tu turno de hoy», que era lo de cada uno) y debajo el
 * resumen del período. El repartidor sigue sin Inicio.
 */
class InicioTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function cobro(User $quien, Package $paquete, float $monto, string $metodo, string $tipo = 'registro'): void
    {
        Movimiento::create([
            'tipo' => $tipo,
            'monto' => $monto,
            'metodo' => $metodo,
            'user_id' => $quien->id,
            'package_id' => $paquete->id,
            'codigo' => $paquete->codigo,
            'concepto' => Movimiento::TIPOS[$tipo],
        ]);
    }

    private function entregar(User $quien, Package $paquete, bool $aDomicilio = false): void
    {
        $paquete->forceFill([
            'estado' => 'entregado',
            'fecha_entrega' => now(),
            'entregado_por' => $quien->id,
            'dias_almacenaje' => 1,
            'domicilio' => $aDomicilio,
        ])->save();
    }

    /**
     * Dos días de oficina entre Franz (administrador) y Ana (caja), mirados el 2 de diciembre a las 15:00.
     * Hoy: 3 paquetes registrados (2 de Franz y 1 de Ana), 2 entregados (uno en la oficina y uno a domicilio) y
     * Bs 21 cobrados (Bs 3 en efectivo y Bs 18 por QR).
     *
     * @return array{0: User, 1: User}
     */
    private function dosDias(): array
    {
        $franz = $this->usuario('admin', ['name' => 'Franz Rojas']);
        $ana = $this->usuario('cajero', ['name' => 'Ana Pérez']);

        // Ayer: Ana registró un paquete, lo entregó y cobró Bs 3 en efectivo
        Carbon::setTestNow('2026-12-01 11:00:00');
        $deAyer = $this->paquete(['registrado_por' => $ana->id]);
        $this->cobro($ana, $deAyer, 3, 'efectivo');
        $this->entregar($ana, $deAyer);

        // Hoy a la mañana: Franz registra dos y Ana uno
        Carbon::setTestNow('2026-12-02 09:30:00');
        $uno = $this->paquete(['registrado_por' => $franz->id]);
        $dos = $this->paquete(['registrado_por' => $franz->id]);
        $this->paquete(['registrado_por' => $ana->id]);

        // Ana entrega uno en la oficina; Franz lleva el otro a domicilio y lo cobra por QR
        Carbon::setTestNow('2026-12-02 11:00:00');
        $this->cobro($ana, $uno, 3, 'efectivo');
        $this->entregar($ana, $uno);
        $this->cobro($franz, $dos, 18, 'qr', 'domicilio');
        $this->entregar($franz, $dos, aDomicilio: true);

        // Y Franz corrige el cobro de ayer: en Inicio esa corrección cuenta ayer, no hoy
        $this->cobro($franz, $deAyer, -3, 'efectivo', 'ajuste');

        Carbon::setTestNow('2026-12-02 15:00:00');

        return [$franz, $ana];
    }

    public function test_hoy_en_la_oficina_es_lo_de_todos_y_lo_ven_igual_caja_y_el_administrador(): void
    {
        [$franz, $ana] = $this->dosDias();

        foreach ([$ana, $franz] as $quien) {
            $this->actingAs($quien);

            Livewire::test(HoyEnLaOficina::class)
                ->assertSeeHtmlInOrder([
                    'Hoy en la oficina',
                    'Registrados hoy', '3', 'paquetes, entre todos',
                    'Entregados hoy', '2', '1 en la oficina · 1 a domicilio',
                    // La corrección del cobro de ayer no le resta a hoy: en el libro de caja, hoy daría Bs 18
                    'Cobrado hoy', 'Bs 21.00', 'Efectivo Bs 3.00 · QR Bs 18.00',
                ])
                // Ya no hay un bloque con lo de cada uno
                ->assertDontSee(['Tu turno de hoy', 'Registraste', 'Cobraste']);
        }
    }

    public function test_caja_ve_el_mismo_resumen_del_periodo_que_el_administrador(): void
    {
        [$franz, $ana] = $this->dosDias();
        $hoy = ['filters' => ['periodo' => 'hoy']];

        foreach ([$ana, $franz] as $quien) {
            $this->actingAs($quien);

            // Todos los bloques de Inicio, sin faltar ninguno
            foreach ((new Dashboard)->getWidgets() as $bloque) {
                $this->assertTrue($bloque::canView(), "{$quien->name} no ve {$bloque}");
            }

            Livewire::test(IngresosStats::class, $hoy)->assertSee(['Ingresos del período', 'Bs 21.00', 'Bs 3.00', 'Bs 18.00']);
            Livewire::test(OperacionStats::class, $hoy)->assertSee(['Paquetes recibidos', 'Paquetes entregados', 'En custodia ahora']);
            // Lo que hizo cada uno, con los dos nombres
            Livewire::test(RankingUsuariosWidget::class, $hoy)->assertSee(['Franz Rojas', 'Ana Pérez']);
            // Y lo que hay que atender, con el efectivo sin cerrar: 3 + 3 − 3
            Livewire::test(AtencionWidget::class, $hoy)->assertSee('4 movimiento(s) sin cerrar')->assertSee('efectivo Bs 3.00');
        }
    }

    public function test_inicio_de_caja(): void
    {
        $this->actingAs($this->usuario('cajero'));

        // El mismo título y el filtro de período, que antes eran solo del administrador
        $this->get('/admin')->assertOk()->assertSee(['Resumen del negocio', 'Período']);
    }

    public function test_inicio_del_administrador(): void
    {
        $this->actingAs($this->usuario('admin'));

        $this->get('/admin')->assertOk()->assertSee(['Resumen del negocio', 'Período']);
    }

    public function test_el_repartidor_sigue_sin_inicio(): void
    {
        $this->actingAs($this->usuario('repartidor'));

        $this->get('/admin')->assertRedirect(MiRuta::getUrl());

        foreach ((new Dashboard)->getWidgets() as $bloque) {
            $this->assertFalse($bloque::canView(), "El repartidor ve {$bloque}");
        }
    }
}
