<?php

namespace Tests\Feature;

use App\Exports\InformeContador;
use App\Filament\Resources\CierreCajaResource\Pages\ListCierres;
use App\Filament\Resources\MovimientoResource\Pages\ListMovimientos;
use App\Models\Bitacora;
use App\Models\CierreCaja;
use App\Models\Impresion;
use App\Models\Movimiento;
use App\Services\CajaAhora;
use App\Services\InformeCaja;
use App\Services\ResumenNegocio;
use App\Services\SalidasCaja;
use App\Services\Sucursales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Corregir un gasto o un retiro mal anotado (App\Services\SalidasCaja::corregir, 22 de diciembre): el libro no se toca y
 * todas las cuentas quedan como si se hubiera anotado bien, sin que la corrección parezca un cobro.
 */
class CorregirSalidaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-22 10:00:00');
        $this->actingAs($this->usuario('admin', ['name' => 'Franz']));
        Sucursales::enPanel(true);
        $p = $this->paquete();
        Movimiento::create(['tipo' => 'registro', 'package_id' => $p->id, 'codigo' => $p->codigo, 'monto' => 300, 'metodo' => 'efectivo']);
    }

    protected function tearDown(): void
    {
        Sucursales::enPanel(false);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function informe(): array
    {
        return InformeCaja::generar('2026-12-01', '2026-12-31');
    }

    public function test_un_monto_mal_escrito(): void
    {
        $salida = SalidasCaja::anotar('gasto', 80, 'efectivo', 'Cinta de embalar', 'materiales');
        $this->assertSame(220.0, CajaAhora::ahora()['en_caja']);

        Livewire::test(ListMovimientos::class)
            ->mountTableAction('corregir', $salida)
            ->assertTableActionDataSet(['tipo' => 'gasto', 'de_donde' => 'efectivo'])
            ->setTableActionData(['monto' => 8, 'motivo' => 'Se escribió 80 y eran 8'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified('Corrección guardada');

        // El de antes sigue igual, y la corrección es un ajuste que cuenta con las salidas
        $this->assertSame(-80.0, (float) $salida->fresh()->monto);
        $correccion = Movimiento::query()->where('corrige_id', $salida->id)->sole();
        $this->assertSame(['ajuste', 'gasto', 'materiales', 'efectivo', 72.0], [$correccion->tipo, $correccion->salida, $correccion->categoria, $correccion->metodo, (float) $correccion->monto]);
        $this->assertSame('Corrección · Gasto · Materiales', SalidasCaja::etiqueta($correccion));

        // Lo cobrado no cambia: devolver un gasto a la caja no es un ingreso
        $ahora = CajaAhora::ahora();
        $this->assertSame([292.0, 8.0, 300.0, 300.0], [$ahora['en_caja'], $ahora['salidas'], $ahora['total'], $ahora['hoy']['efectivo']]);
        $this->assertSame(300.0, (float) ResumenNegocio::ingresos(today(), today())['total']);
        $d = $this->informe();
        $this->assertSame([['categoria' => 'Gasto · Materiales', 'cantidad' => 1, 'efectivo' => 8.0, 'cuenta' => 0.0, 'total' => 8.0]], $d['salidas_por_categoria']->all());
        $this->assertSame([292.0, -8.0, 0.0, 1], [$d['totales']['total'], $d['totales']['salidas'], $d['totales']['ajustes'], $d['totales']['salidas_cantidad']]);
        $this->assertSame(0, $d['por_tipo']->firstWhere('tipo', 'Ajuste')['cantidad']);
        $this->assertCount(10, (new InformeContador('2026-12-01', '2026-12-31'))->sheets());

        $bitacora = Bitacora::query()->latest('id')->first();
        $this->assertSame('Corrigió un gasto de caja', $bitacora->descripcion);
        $this->assertStringContainsString('Se escribió 80', json_encode($bitacora->cambios, JSON_UNESCAPED_UNICODE));
    }

    public function test_era_un_retiro_y_de_la_cuenta_y_despues_no_salio_nada(): void
    {
        $salida = SalidasCaja::anotar('gasto', 50, 'efectivo', 'Para depositar', 'otro');

        SalidasCaja::corregir($salida, 'retiro', 60, 'qr', 'Era un retiro, de la cuenta');
        $this->assertSame(['tipo' => 'retiro', 'categoria' => null, 'de_donde' => 'qr', 'monto' => 60.0], SalidasCaja::comoQuedo($salida));
        $ahora = CajaAhora::ahora();
        $this->assertSame([300.0, -60.0], [$ahora['en_caja'], $ahora['qr']]);
        $categorias = $this->informe()['salidas_por_categoria']->pluck('total', 'categoria');
        $this->assertSame([0.0, 60.0], [abs($categorias['Gasto · Otro']), $categorias['Retiro']]);

        // Se puede corregir otra vez, desde como quedó
        SalidasCaja::corregir($salida, 'retiro', 0, 'qr', 'Al final no se sacó');
        $this->assertSame(0.0, SalidasCaja::comoQuedo($salida)['monto']);
        $this->assertSame(300.0, (float) Movimiento::query()->sum('monto'));

        foreach ([['retiro', 0, 'qr', 'Otra vez lo mismo'], ['sueldo', 5, 'efectivo', 'Eso no es'], ['retiro', 5, 'efectivo', ''], ['retiro', -1, 'efectivo', 'Negativo'], ['retiro', 5, 'otra', 'De otro lado']] as $malo) {
            $antes = Movimiento::count();

            try {
                SalidasCaja::corregir($salida, ...$malo);
                $this->fail('No tendría que guardarse: ' . $malo[3]);
            } catch (InvalidArgumentException) {
                $this->assertSame($antes, Movimiento::count());
            }
        }
    }

    public function test_de_un_dia_ya_cerrado_no_mueve_la_caja_de_hoy(): void
    {
        $salida = SalidasCaja::anotar('gasto', 80, 'efectivo', 'Cinta', 'materiales');
        // Eran 8: en la caja había 292, y al cerrar sobraron 72
        Livewire::test(ListCierres::class)->callAction('cerrar_caja', data: ['fondo_inicial' => 0, 'contado' => 292, 'retiro' => 0, 'nota' => 'Sobran 72'])->assertHasNoActionErrors();
        $this->assertSame(292.0, CajaAhora::ahora()['en_caja']);

        Carbon::setTestNow('2026-12-23 10:00:00');
        Livewire::test(ListMovimientos::class)
            ->filterTable('periodo', 'todo')
            ->mountTableAction('corregir', $salida)
            ->assertSee('esa plata ya se contó')
            ->setTableActionData(['monto' => 8, 'motivo' => 'Eran 8'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertSame([292.0, 0.0], [CajaAhora::ahora()['en_caja'], CajaAhora::ahora()['salidas']]);
        // El cierre de ese día sigue mostrando lo que se anotó, y el próximo no trae la corrección
        $this->assertSame([80.0], array_column(CierreCaja::query()->sole()->comoCalculo()['lista_salidas'], 'monto'));
        $this->assertSame([], CierreCaja::calcularDesdeEstado(['hasta_id' => CierreCaja::ultimoMovimiento(), 'contado' => 292])['lista_salidas']);
        $this->assertSame(8.0, $this->informe()['salidas_por_categoria']->sole()['total']);
        $this->assertSame(['gasto', 'materiales', 'efectivo', 8.0], array_values(SalidasCaja::comoQuedo($salida)));
    }

    public function test_solo_un_administrador_y_solo_una_salida(): void
    {
        $salida = SalidasCaja::anotar('retiro', 50, 'efectivo', 'Para depositar');
        $cobro = Movimiento::query()->where('tipo', 'registro')->sole();
        Livewire::test(ListMovimientos::class)->assertTableActionVisible('corregir', $salida)->assertTableActionHidden('corregir', $cobro);
        $this->assertFalse(SalidasCaja::puedeCorregir($cobro));

        $this->actingAs($this->usuario('cajero'));
        Sucursales::olvidarFiltro();
        Livewire::test(ListMovimientos::class)->assertTableActionHidden('corregir', $salida);
        $this->expectException(HttpException::class);
        SalidasCaja::corregir($salida, 'retiro', 5, 'efectivo', 'No puede');
    }

    public function test_una_descripcion_larga_entra_en_la_base(): void
    {
        $salida = SalidasCaja::anotar('gasto', 5, 'efectivo', str_repeat('Cinta ', 60), 'materiales');
        $this->assertLessThanOrEqual(160, mb_strlen($salida->concepto));
        SalidasCaja::corregir($salida, 'gasto', 6, 'efectivo', str_repeat('Porque sí ', 40));
        $correccion = Movimiento::query()->where('corrige_id', $salida->id)->sole();
        $this->assertLessThanOrEqual(160, max(mb_strlen($correccion->concepto), mb_strlen($correccion->nota)));
    }

    public function test_al_cerrar_se_ve_cada_gasto_y_retiro_tambien_los_del_qr(): void
    {
        config(['encarbox.impresion' => 'cola', 'encarbox.imprimir_al_registrar' => true]);
        SalidasCaja::anotar('gasto', 12.5, 'efectivo', 'Cinta de embalar');
        SalidasCaja::anotar('retiro', 100, 'qr', 'Pasado a la cuenta de un socio');
        $mal = SalidasCaja::anotar('gasto', 30, 'efectivo', 'Esto no salió');
        SalidasCaja::corregir($mal, 'gasto', 0, 'efectivo', 'No salió nada');

        Livewire::test(ListCierres::class)
            ->mountAction('cerrar_caja')
            ->assertSee(['Gastos y retiros desde el último cierre', 'Gasto · Cinta de embalar', 'Bs 12.50', 'Retiro · Pasado a la cuenta de un socio', 'La cuenta (QR o banco)'])
            ->assertDontSee('Esto no salió')
            ->setActionData(['fondo_inicial' => 0, 'contado' => 287.5, 'retiro' => 0])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        // Y el ticket del cierre
        $ticket = base64_decode(Impresion::query()->latest('id')->firstOrFail()->datos);
        foreach (['Gastos y retiros', '22/12 Gasto', 'Cinta de embalar', '22/12 Retiro (QR)', 'Pasado a la cuenta de un socio'] as $texto) {
            $this->assertStringContainsString($texto, $ticket);
        }
        $this->assertStringNotContainsString('Esto no sali', $ticket);

        $cierre = CierreCaja::query()->sole();
        $this->assertSame([12.5, 100.0], array_column($cierre->comoCalculo()['lista_salidas'], 'monto'));
        Livewire::test(ListCierres::class)->mountTableAction('view', $cierre)->assertSee(['Gastos y retiros', 'Cinta de embalar']);
    }
}
