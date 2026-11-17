<?php

namespace Tests\Feature;

use App\Models\CierreCaja;
use App\Models\Movimiento;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
