<?php

namespace Tests\Unit;

use App\Models\Package;
use App\Services\CobroDomicilio;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * El almacenaje que paga el destinatario: la tarifa del paquete por cada período de 7 días.
 * Los primeros 7 días son un período; del día 8 al 14, dos; y así.
 */
class AlmacenajeTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un paquete que ingresó hace $dias días, sin guardarlo en la base. */
    private function paqueteDeHace(int $dias, float $tarifa = 3): Package
    {
        Carbon::setTestNow('2026-11-17 10:00:00');

        $paquete = new Package(['costo_almacenaje' => $tarifa]);
        $paquete->created_at = now()->subDays($dias)->setTime(16, 30);

        return $paquete;
    }

    public static function diasYPeriodos(): array
    {
        return [
            'el mismo día' => [0, 1],
            '1 día' => [1, 1],
            '6 días' => [6, 1],
            '7 días' => [7, 1],
            '8 días' => [8, 2],
            '14 días' => [14, 2],
            '15 días' => [15, 3],
            '30 días' => [30, 5],
        ];
    }

    #[DataProvider('diasYPeriodos')]
    public function test_cada_periodo_de_7_dias_que_empezo_se_cobra(int $dias, int $periodos): void
    {
        $paquete = $this->paqueteDeHace($dias);

        $this->assertSame($dias, $paquete->diasAlmacenaje());
        $this->assertSame($periodos, $paquete->periodosAlmacenaje());
        $this->assertSame(round($periodos * 3.0, 2), $paquete->almacenajeTotal());
    }

    public function test_los_dias_se_cuentan_por_fecha_y_no_por_horas(): void
    {
        // Ingresó a las 23:50 y se retira a las 08:00 del día siguiente: es 1 día
        Carbon::setTestNow('2026-11-17 08:00:00');
        $paquete = new Package(['costo_almacenaje' => 3]);
        $paquete->created_at = Carbon::parse('2026-11-16 23:50:00');

        $this->assertSame(1, $paquete->diasAlmacenaje());
    }

    public function test_un_paquete_entregado_deja_de_sumar_dias(): void
    {
        $paquete = $this->paqueteDeHace(20);
        $paquete->fecha_entrega = now()->subDays(17);

        $this->assertSame(3, $paquete->diasAlmacenaje());
        $this->assertSame(3.0, $paquete->almacenajeTotal());
    }

    public function test_el_recargo_es_por_cada_periodo_despues_del_primero(): void
    {
        $this->assertSame(0, $this->paqueteDeHace(7)->semanasConRecargo());
        $this->assertSame(0.0, $this->paqueteDeHace(7)->recargoPendiente());

        $this->assertSame(1, $this->paqueteDeHace(8)->semanasConRecargo());
        $this->assertSame(3.0, $this->paqueteDeHace(8)->recargoPendiente());

        $this->assertSame(2, $this->paqueteDeHace(15)->semanasConRecargo());
        $this->assertSame(6.0, $this->paqueteDeHace(15)->recargoPendiente());
    }

    public function test_la_tarifa_del_paquete_manda(): void
    {
        $this->assertSame(5.0, $this->paqueteDeHace(2, 5)->almacenajeTotal());
        $this->assertSame(14.0, $this->paqueteDeHace(9, 7)->almacenajeTotal());
        $this->assertSame(4.5, $this->paqueteDeHace(0, 4.5)->almacenajeTotal());
    }

    public function test_el_cobro_del_domicilio_calcula_el_almacenaje_al_dia_de_la_entrega(): void
    {
        $paquete = $this->paqueteDeHace(6);

        // Hoy son 6 días (un período); si se entrega en 2 días serán 8 (dos períodos)
        $this->assertSame(3.0, CobroDomicilio::almacenajeAl($paquete, now()));
        $this->assertSame(6.0, CobroDomicilio::almacenajeAl($paquete, now()->addDays(2)));
    }
}
