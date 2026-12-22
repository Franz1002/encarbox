<?php

namespace Tests\Feature;

use App\Filament\Pages\ResultadoMes;
use App\Models\CierreCaja;
use App\Models\Movimiento;
use App\Models\Sucursal;
use App\Models\WhatsappMensaje;
use App\Services\InformeCaja;
use App\Services\ResultadoDelMes;
use App\Services\SalidasCaja;
use App\Services\Sucursales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El resultado del mes (App\Services\ResultadoDelMes, 22 de diciembre). Franz eligió: los retiros aparte y sin restar
 * (1A), solo administradores (2A), y el WhatsApp aparte y sin restar, porque lo paga un socio.
 * Solo la plata que sale de la caja o del QR: los sueldos los lleva el contador, y por eso no dice «ganancia».
 */
class ResultadoDelMesTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $quillacollo;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-20 10:00:00');
        $this->quillacollo = Sucursal::query()->where('nombre', 'Quillacollo')->sole();
        $this->actingAs($this->usuario('admin'));
        Sucursales::enPanel(true);
    }

    protected function tearDown(): void
    {
        Sucursales::enPanel(false);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cobro(string $tipo, float $monto, ?Sucursal $sucursal = null, string $metodo = 'efectivo'): Movimiento
    {
        $p = $this->paquete([], $sucursal !== null ? ['sucursal_id' => $sucursal->id] : []);

        return Movimiento::create(['tipo' => $tipo, 'package_id' => $p->id, 'codigo' => $p->codigo, 'monto' => $monto, 'metodo' => $metodo]);
    }

    public function test_entro_menos_gastos_y_los_retiros_y_el_whatsapp_aparte(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true]);
        $this->cobro('registro', 3000);
        $this->cobro('recargo', 500, metodo: 'qr');
        $this->cobro('domicilio', 1520);
        // Un domicilio devuelto ya no es plata que entró
        $this->cobro('domicilio', -20);
        SalidasCaja::anotar('gasto', 1500, 'efectivo', 'Estantes');
        $gasto = SalidasCaja::anotar('gasto', 800, 'qr', 'Internet');
        // Eran 80: la corrección baja el gasto, no sube lo que entró
        SalidasCaja::corregir($gasto, 'gasto', 80, 'qr', 'Eran 80');
        SalidasCaja::anotar('retiro', 700, 'efectivo', 'Se lo llevó un socio');
        // Y lo que se sacó al cerrar la caja
        CierreCaja::create(['desde_id' => 0, 'hasta_id' => 1, 'movimientos' => 1, 'fondo_inicial' => 0, 'efectivo_cobrado' => 0, 'efectivo_esperado' => 0, 'efectivo_contado' => 500, 'diferencia' => 0, 'retiro' => 500, 'fondo_final' => 0, 'qr_esperado' => 0, 'resumen' => []]);
        WhatsappMensaje::create(['direccion' => 'saliente', 'telefono' => '59170000001', 'tipo' => 'template', 'plantilla' => 'x', 'estado' => 'delivered', 'cobrado' => true, 'categoria' => 'utility']);

        $r = ResultadoDelMes::de(now());
        $this->assertSame(['almacenaje' => 3500.0, 'domicilios' => 1500.0, 'ajustes' => 0.0, 'total' => 5000.0], $r['entro']);
        $this->assertSame([['Estantes', 'efectivo', 1500.0], ['Internet', 'qr', 80.0]], array_map(fn (array $g): array => [$g['concepto'], $g['de'], $g['monto']], $r['gastos']));
        $this->assertSame([1580.0, 3420.0], [$r['gastos_total'], $r['queda']]);
        $this->assertSame(['Al cerrar la caja', 'Se lo llevó un socio'], collect($r['retiros'])->pluck('concepto')->sort()->values()->all());
        $this->assertSame(1200.0, $r['retiros_total']);
        $this->assertNotNull($r['whatsapp']);
        $this->assertNull($r['faltan_gastos']);

        // Lo mismo que el Excel del contador: su total es lo que entró menos los gastos y los retiros anotados
        $this->assertSame($r['queda'] - 700.0, InformeCaja::generar('2027-01-01', '2027-01-31')['totales']['total']);

        Livewire::test(ResultadoMes::class)
            ->assertSee(['Queda', 'Bs 3420', 'Bs 1200', 'Lo paga un socio', 'Estantes', 'No es la ganancia del negocio'])
            ->assertDontSee('Por sucursal');
    }

    public function test_cada_mes_lo_suyo_y_los_de_antes_avisan_que_faltan_gastos(): void
    {
        Carbon::setTestNow('2026-11-10 10:00');
        $this->cobro('registro', 100);
        Carbon::setTestNow('2026-12-31 23:59:30');
        $this->cobro('registro', 200);
        Carbon::setTestNow('2027-01-01 00:00:10');
        $this->cobro('registro', 300);
        SalidasCaja::anotar('gasto', 400, 'efectivo', 'Estantes');
        Carbon::setTestNow('2027-01-20 10:00');

        $this->assertSame(['2027-01', '2026-12', '2026-11'], array_keys(ResultadoDelMes::meses()));
        $this->assertSame([-100.0, 200.0, 100.0], array_column(ResultadoDelMes::anteriores(), 'queda'));
        $this->assertSame([false, true, true], array_column(ResultadoDelMes::anteriores(), 'faltan_gastos'));

        Livewire::test(ResultadoMes::class)
            ->assertSee('Se gastó más de lo que entró')
            ->set('mes', '2026-12')
            ->assertSee(['Bs 200', 'Los gastos y retiros se anotan desde el 21 de diciembre'])
            ->set('mes', '2026-11')
            ->assertSee('todavía no se anotaban')
            // Uno que no existe: el de ahora
            ->set('mes', '1999-01')
            ->assertSee('Se gastó más de lo que entró');
    }

    public function test_cada_sucursal_la_suya_y_el_general_todas(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true]);
        $this->quillacollo->forceFill(['activa' => true])->save();
        Sucursales::olvidarFiltro();
        $this->cobro('registro', 1000);
        $this->cobro('registro', 300, $this->quillacollo);

        $this->assertSame(1300.0, ResultadoDelMes::de(now())['queda']);
        $this->assertSame([['Cochabamba', 1000.0], ['Quillacollo', 300.0]], array_map(fn (array $s): array => [$s['nombre'], $s['queda']], ResultadoDelMes::porSucursal(now())));
        Livewire::test(ResultadoMes::class)->assertSee(['Por sucursal', 'Todas las sucursales', 'Bs 1300']);

        // El administrador de Quillacollo: solo lo suyo, y sin el WhatsApp, que es de toda la empresa
        $this->actingAs($this->usuario('admin', ['sucursal_id' => $this->quillacollo->id]));
        Sucursales::olvidarFiltro();
        $r = ResultadoDelMes::de(now());
        $this->assertSame([300.0, null, []], [$r['queda'], $r['whatsapp'], ResultadoDelMes::porSucursal(now())]);
        Livewire::test(ResultadoMes::class)->assertSee('Bs 300')->assertDontSee(['Bs 1000', 'Bs 1300', 'Lo paga un socio']);
    }

    public function test_caja_y_el_repartidor_no_lo_ven(): void
    {
        foreach (['cajero', 'repartidor'] as $rol) {
            $this->actingAs($this->usuario($rol));
            $this->assertFalse(ResultadoMes::canAccess());
            $this->get('/admin/resultado-del-mes')->assertForbidden();
        }
    }
}
