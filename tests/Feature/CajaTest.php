<?php

namespace Tests\Feature;

use App\Filament\Resources\CierreCajaResource\Pages\ListCierres;
use App\Models\CierreCaja;
use App\Models\Movimiento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** El libro de caja y los cierres no se editan ni se borran: una corrección es un movimiento de ajuste. */
class CajaTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_movimiento_no_se_puede_cambiar_ni_borrar(): void
    {
        $cajero = $this->usuario('cajero');
        $this->actingAs($cajero);

        $movimiento = Movimiento::create(['tipo' => 'registro', 'monto' => 3, 'metodo' => 'efectivo', 'concepto' => 'Almacenaje']);

        // Anota quién cobró y cuándo
        $this->assertSame($cajero->id, $movimiento->user_id);
        $this->assertSame($cajero->name, $movimiento->user_nombre);
        $this->assertNotNull($movimiento->fecha);

        $this->assertFalse($movimiento->update(['monto' => 1]));
        $this->assertFalse($movimiento->delete());

        $guardado = Movimiento::find($movimiento->id);
        $this->assertNotNull($guardado);
        $this->assertSame('3.00', (string) $guardado->monto);
    }

    public function test_un_cierre_no_se_puede_cambiar_ni_borrar(): void
    {
        $this->actingAs($this->usuario('admin'));

        $cierre = CierreCaja::create([
            'desde_id' => 0,
            'hasta_id' => 10,
            'efectivo_esperado' => 100,
            'efectivo_contado' => 100,
        ]);

        $this->assertFalse($cierre->update(['efectivo_contado' => 50]));
        $this->assertFalse($cierre->delete());
        $this->assertSame('100.00', (string) CierreCaja::find($cierre->id)->efectivo_contado);
    }

    /** Un cierre hecho por esa persona, como el que guarda «Cerrar caja». */
    private function cierrePor(\App\Models\User $quien, int $desde, int $hasta, float $diferencia = 0): CierreCaja
    {
        $this->actingAs($quien);

        return CierreCaja::create([
            'desde_id' => $desde,
            'hasta_id' => $hasta,
            'efectivo_esperado' => 100,
            'efectivo_contado' => 100 + $diferencia,
            'diferencia' => $diferencia,
        ]);
    }

    /** Desde el 2 de diciembre, a pedido de Franz: todos ven los cierres de todos (antes, cada cajero solo los suyos). */
    public function test_todos_ven_los_cierres_de_todos(): void
    {
        $franz = $this->usuario('admin', ['name' => 'Franz Rojas']);
        $ana = $this->usuario('cajero', ['name' => 'Ana Pérez']);
        $diego = $this->usuario('cajero', ['name' => 'Diego Mamani']);

        $deFranz = $this->cierrePor($franz, 0, 10);
        $deAna = $this->cierrePor($ana, 10, 20, -5);
        $deDiego = $this->cierrePor($diego, 20, 30);

        foreach ([$ana, $diego, $franz] as $quien) {
            $this->actingAs($quien);

            Livewire::test(ListCierres::class)
                ->assertCanSeeTableRecords([$deFranz, $deAna, $deDiego])
                // El filtro por cajero, también para caja
                ->filterTable('user_id', $ana->id)
                ->assertCanSeeTableRecords([$deAna])
                ->assertCanNotSeeTableRecords([$deFranz, $deDiego]);
        }

        // El repartidor sigue sin la caja
        $this->actingAs($this->usuario('repartidor'))->get('/admin/cierre-cajas')->assertForbidden();
    }
}
