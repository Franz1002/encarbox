<?php

namespace Tests\Feature;

use App\Exports\InformeContador;
use App\Filament\Pages\CajaAhora as PaginaCajaAhora;
use App\Filament\Resources\CierreCajaResource\Pages\ListCierres;
use App\Models\Bitacora;
use App\Models\CierreCaja;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\CajaAhora;
use App\Services\InformeCaja;
use App\Services\PagoRemitente;
use App\Services\Sucursales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Una caja por sucursal, con sus salidas y el cierre en un paso (V4, parte 4c, 21 de diciembre; Franz eligió 1A, 2A,
 * 3A y 4A, y pidió «cada sucursal su propia caja»). Y lo que pidió el contador: los gastos y retiros, un Excel por mes
 * y los paquetes y domicilios por precio.
 */
class CajaSucursalTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $cochabamba;

    private Sucursal $quillacollo;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 10:00:00');
        $this->cochabamba = Sucursal::query()->where('principal', true)->sole();
        $this->quillacollo = Sucursal::query()->where('nombre', 'Quillacollo')->sole();
        Sucursales::enPanel(true);
    }

    protected function tearDown(): void
    {
        Sucursales::enPanel(false);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function activarQuillacollo(): void
    {
        $this->quillacollo->forceFill(['activa' => true])->save();
        Sucursales::olvidarFiltro();
    }

    private function caja(Sucursal $sucursal, string $rol = 'cajero'): User
    {
        $cuenta = $this->usuario($rol, ['sucursal_id' => $sucursal->getKey()]);
        $this->actingAs($cuenta);
        Sucursales::olvidarFiltro();

        return $cuenta;
    }

    /** Un cobro en efectivo del almacenaje de un paquete de esa sucursal. */
    private function cobro(Sucursal $sucursal, float $monto, string $metodo = 'efectivo', array $paquete = []): Movimiento
    {
        $p = $this->paquete($paquete, ['sucursal_id' => $sucursal->getKey()]);

        return Movimiento::create(['tipo' => 'registro', 'package_id' => $p->getKey(), 'codigo' => $p->codigo, 'monto' => $monto, 'metodo' => $metodo]);
    }

    public function test_cada_cobro_va_a_la_caja_de_su_paquete_y_cada_caja_ve_lo_suyo(): void
    {
        $this->caja($this->cochabamba);
        $deCochabamba = $this->cobro($this->cochabamba, 10);
        // Un repartidor de Cochabamba cobra en la puerta un paquete de Quillacollo: va a la caja de Quillacollo
        $this->caja($this->cochabamba, 'repartidor');
        $deQuillacollo = $this->cobro($this->quillacollo, 7);

        $this->assertSame($this->cochabamba->getKey(), $deCochabamba->sucursal_id);
        $this->assertSame($this->quillacollo->getKey(), $deQuillacollo->sucursal_id);

        $this->caja($this->quillacollo);
        $this->assertSame(7.0, CajaAhora::ahora()['efectivo']);
        $this->assertSame([$deQuillacollo->getKey()], Movimiento::query()->pluck('id')->all());

        $this->caja($this->cochabamba);
        $this->assertSame(10.0, CajaAhora::ahora()['efectivo']);
    }

    public function test_anotar_un_gasto_lo_resta_de_la_caja_y_queda_en_la_bitacora(): void
    {
        Storage::fake('local');
        $this->caja($this->cochabamba);
        $this->cobro($this->cochabamba, 50);

        Livewire::test(PaginaCajaAhora::class)
            ->callAction('anotarSalida', data: [
                'tipo' => 'gasto',
                'categoria' => 'materiales',
                'monto' => '12.50',
                'de_donde' => 'efectivo',
                'descripcion' => 'Cinta de embalar',
                'comprobante' => [UploadedFile::fake()->image('recibo.jpg', 400, 300)],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Gasto anotado: Bs 12.50');

        $gasto = Movimiento::query()->where('tipo', 'gasto')->sole();
        $this->assertSame(-12.5, (float) $gasto->monto);
        $this->assertSame('materiales', $gasto->categoria);
        $this->assertSame('Cinta de embalar', $gasto->concepto);
        $this->assertSame($this->cochabamba->getKey(), $gasto->sucursal_id);
        $this->assertStringStartsWith('private/salidas/', $gasto->comprobante);
        Storage::disk('local')->assertExists($gasto->comprobante);

        // Se resta de lo que tendría que haber, aparte de lo cobrado
        $ahora = CajaAhora::ahora();
        $this->assertSame(50.0, $ahora['efectivo']);
        $this->assertSame(12.5, $ahora['salidas']);
        $this->assertSame(37.5, $ahora['en_caja']);

        $anotada = Bitacora::query()->latest('id')->first();
        $this->assertSame('Anotó un gasto de caja', $anotada->descripcion);
        $this->assertSame(['Monto: Bs 12.50', 'Categoría: Materiales', 'De: Efectivo de la caja', 'Detalle: Cinta de embalar', 'Recibo: con foto'], $anotada->lineas());

        // El recibo se ve con sesión, solo en su sucursal
        $url = route('filament.admin.caja.salida.recibo', ['movimiento' => $gasto->getKey()]);
        Sucursales::enPanel(false);
        $this->get($url)->assertOk();
        $this->actingAs($this->usuario('cajero', ['sucursal_id' => $this->quillacollo->getKey()]))->get($url)->assertNotFound();
        $this->actingAs($this->usuario('repartidor'))->get($url)->assertForbidden();
    }

    public function test_un_retiro_y_lo_que_no_se_puede_anotar(): void
    {
        $this->caja($this->cochabamba);

        // Un retiro no lleva categoría, pero sí para quién
        Livewire::test(PaginaCajaAhora::class)
            ->callAction('anotarSalida', data: ['tipo' => 'retiro', 'monto' => '100', 'de_donde' => 'efectivo', 'descripcion' => 'Se lo llevó Franz para depositar'])
            ->assertHasNoActionErrors();
        $this->assertSame(-100.0, (float) Movimiento::query()->where('tipo', 'retiro')->sole()->monto);

        // Un gasto sin categoría, o sin monto: no
        Livewire::test(PaginaCajaAhora::class)
            ->callAction('anotarSalida', data: ['tipo' => 'gasto', 'categoria' => null, 'monto' => '20', 'de_donde' => 'efectivo', 'descripcion' => 'Pasajes'])
            ->assertHasActionErrors(['categoria' => 'required']);
        Livewire::test(PaginaCajaAhora::class)
            ->callAction('anotarSalida', data: ['tipo' => 'gasto', 'categoria' => 'transporte', 'monto' => '0', 'de_donde' => 'efectivo', 'descripcion' => 'Pasajes'])
            ->assertHasActionErrors(['monto']);
        $this->assertSame(1, Movimiento::query()->count());

        // Una salida no se edita ni se borra, como todo el libro
        $retiro = Movimiento::query()->sole();
        $retiro->monto = -1;
        $this->assertFalse($retiro->save());
        $this->assertFalse($retiro->delete());
    }

    public function test_el_repartidor_no_anota_salidas(): void
    {
        $this->caja($this->cochabamba, 'repartidor');

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        \App\Services\SalidasCaja::anotar('gasto', 10, 'efectivo', 'Pasajes', 'transporte');
    }

    public function test_el_cierre_en_un_paso_cuenta_las_salidas_y_cada_sucursal_cierra_la_suya(): void
    {
        // Cochabamba ya tiene su cierre
        $this->caja($this->cochabamba);
        $this->cobro($this->cochabamba, 30);
        Livewire::test(ListCierres::class)
            ->callAction('cerrar_caja', data: ['fondo_inicial' => 100, 'contado' => 130, 'retiro' => 0])
            ->assertHasNoActionErrors();
        $this->assertSame(1, CierreCaja::query()->count());

        // Quillacollo cierra la suya por primera vez (el primer cierre de cada una empieza en 0)
        $this->activarQuillacollo();
        $this->caja($this->quillacollo);
        $this->cobro($this->quillacollo, 40);
        \App\Services\SalidasCaja::anotar('gasto', 5, 'efectivo', 'Pasajes', 'transporte');

        Livewire::test(ListCierres::class)
            ->mountAction('cerrar_caja')
            ->assertActionDataSet(['hasta_id' => CierreCaja::ultimoMovimiento()])
            ->setActionData(['fondo_inicial' => 50, 'contado' => 85, 'retiro' => 20])
            // 50 de fondo + 40 cobrados − 5 de salidas = 85: cuadra, y quedan 65 de cambio
            ->assertSee(['Bs 85', 'menos las salidas (Bs 5)', 'Cuadra', 'Queda de cambio para mañana: Bs 65'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $cierre = CierreCaja::query()->sole();
        $this->assertSame($this->quillacollo->getKey(), $cierre->sucursal_id);
        $this->assertSame(0, (int) $cierre->desde_id);
        $this->assertSame(40.0, (float) $cierre->efectivo_cobrado);
        $this->assertSame(5.0, (float) $cierre->resumen['salidas']);
        $this->assertSame(85.0, (float) $cierre->efectivo_esperado);
        $this->assertSame(0.0, (float) $cierre->diferencia);
        $this->assertSame(65.0, (float) $cierre->fondo_final);
        $this->assertFalse(CierreCaja::hayPendientes());

        // Cochabamba no ve el de Quillacollo, y su caja sigue con sus números
        $this->caja($this->cochabamba);
        $this->assertSame(1, CierreCaja::query()->count());
        $this->assertSame(130.0, (float) CierreCaja::ultimo()->fondo_final);
    }

    public function test_si_no_cuadra_pide_una_nota(): void
    {
        $this->caja($this->cochabamba);
        $this->cobro($this->cochabamba, 30);

        Livewire::test(ListCierres::class)
            ->callAction('cerrar_caja', data: ['fondo_inicial' => 0, 'contado' => 25, 'retiro' => 0])
            ->assertHasActionErrors(['nota' => 'required']);
        $this->assertSame(0, CierreCaja::query()->count());

        Livewire::test(ListCierres::class)
            ->callAction('cerrar_caja', data: ['fondo_inicial' => 0, 'contado' => 25, 'retiro' => 0, 'nota' => 'Faltan 5 de un vuelto mal dado'])
            ->assertHasNoActionErrors();
        $this->assertSame(-5.0, (float) CierreCaja::query()->sole()->diferencia);
    }

    public function test_el_general_mirando_todas_con_dos_sucursales_elige_una_caja(): void
    {
        $this->activarQuillacollo();
        $general = $this->usuario('admin');
        $this->actingAs($general);
        Sucursales::olvidarFiltro();
        $this->cobro($this->cochabamba, 30);

        $this->assertNull(Sucursales::deLaCaja());
        Livewire::test(PaginaCajaAhora::class)
            ->assertSee('Cada sucursal tiene su propia caja')
            ->assertActionHidden('anotarSalida');
        Livewire::test(ListCierres::class)->assertActionDisabled('cerrar_caja');

        // Elige Quillacollo arriba: ve su caja
        $general->forceFill(['sucursal_vista_id' => $this->quillacollo->getKey()])->saveQuietly();
        Sucursales::olvidarFiltro();
        $this->assertSame($this->quillacollo->getKey(), Sucursales::deLaCaja());
        Livewire::test(PaginaCajaAhora::class)->assertSee('Caja de Quillacollo')->assertActionVisible('anotarSalida');
    }

    public function test_el_excel_del_contador_trae_las_salidas_los_cierres_y_los_paquetes_por_precio(): void
    {
        $this->caja($this->cochabamba);
        $entregado = fn (float $tarifa, array $mas = []) => $this->paquete(['costo_almacenaje' => $tarifa], $mas + [
            'estado' => 'entregado', 'fecha_entrega' => now(), 'sucursal_id' => $this->cochabamba->getKey(),
        ]);

        // Dos de Bs 3 (uno estuvo dos semanas: pagó Bs 6) y uno de Bs 2; y dos domicilios de Bs 15 y uno de Bs 20
        foreach ([[3, 6], [3, 3], [2, 2]] as [$tarifa, $pago]) {
            $p = $entregado($tarifa);
            Movimiento::create(['tipo' => 'registro', 'package_id' => $p->getKey(), 'monto' => $pago, 'metodo' => 'efectivo']);
        }
        foreach ([15, 15, 20] as $precio) {
            $entregado(3, ['domicilio' => true, 'domicilio_monto' => $precio, 'domicilio_estado' => 'entregado']);
        }
        // Uno de Quillacollo no entra en el de Cochabamba
        $this->paquete(['costo_almacenaje' => 5], ['estado' => 'entregado', 'fecha_entrega' => now(), 'sucursal_id' => $this->quillacollo->getKey()]);

        \App\Services\SalidasCaja::anotar('gasto', 8, 'efectivo', 'Pasajes', 'transporte');
        \App\Services\SalidasCaja::anotar('retiro', 10, 'efectivo', 'Para depositar');

        $d = InformeCaja::generar('2026-12-01', '2026-12-31');

        $this->assertSame([
            ['tarifa' => 2.0, 'paquetes' => 1, 'cobrado' => 2.0],
            ['tarifa' => 3.0, 'paquetes' => 5, 'cobrado' => 9.0],
        ], $d['paquetes_por_tarifa']->all());
        // Los mismos 6, por lo cobrado: el de dos semanas va en Bs 6; los domicilios, sin almacenaje anotado, en Bs 0
        $this->assertSame([
            ['monto' => 0.0, 'paquetes' => 3, 'cobrado' => 0.0],
            ['monto' => 2.0, 'paquetes' => 1, 'cobrado' => 2.0],
            ['monto' => 3.0, 'paquetes' => 1, 'cobrado' => 3.0],
            ['monto' => 6.0, 'paquetes' => 1, 'cobrado' => 6.0],
        ], $d['paquetes_por_cobrado']->all());
        $this->assertSame([
            ['precio' => 15.0, 'domicilios' => 2, 'total' => 30.0],
            ['precio' => 20.0, 'domicilios' => 1, 'total' => 20.0],
        ], $d['domicilios_por_precio']->all());
        $this->assertSame([
            ['categoria' => 'Gasto · Transporte', 'cantidad' => 1, 'efectivo' => 8.0, 'cuenta' => 0.0, 'total' => 8.0],
            ['categoria' => 'Retiro', 'cantidad' => 1, 'efectivo' => 10.0, 'cuenta' => 0.0, 'total' => 10.0],
        ], $d['salidas_por_categoria']->all());
        // Los cobros por tipo no traen las salidas; el total es lo que entró menos lo que salió
        $this->assertNotContains('Gasto', $d['por_tipo']->pluck('tipo')->all());
        $this->assertSame(11.0 - 18.0, $d['totales']['total']);

        $hojas = collect((new InformeContador('2026-12-01', '2026-12-31'))->sheets())->map->title()->all();
        $this->assertSame(['Resumen', 'Movimientos', 'Por día', 'Por usuario', 'Modificados y ajustes', 'Salidas', 'Cierres', 'Paquetes por tarifa', 'Paquetes por lo cobrado', 'Domicilios por precio'], $hojas);

        // El archivo de verdad se arma entero, y las dos hojas de paquetes suman lo mismo
        $archivo = tempnam(sys_get_temp_dir(), 'contador');
        file_put_contents($archivo, \Maatwebsite\Excel\Facades\Excel::raw(new InformeContador('2026-12-01', '2026-12-31'), \Maatwebsite\Excel\Excel::XLSX));
        $libro = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx')->load($archivo);
        unlink($archivo);
        $total = fn (string $hoja): array => array_map('floatval', array_slice(collect($libro->getSheetByName($hoja)->toArray(null, true, false))->firstWhere(0, 'TOTAL'), 1, 2));
        $this->assertSame([6.0, 11.0], $total('Paquetes por tarifa'));
        $this->assertSame([6.0, 11.0], $total('Paquetes por lo cobrado'));
    }

    public function test_lo_cobrado_de_un_paquete_no_depende_de_la_caja_ni_cuenta_un_pago_quitado(): void
    {
        $this->caja($this->quillacollo);
        $entregado = ['estado' => 'entregado', 'fecha_entrega' => now(), 'sucursal_id' => $this->quillacollo->getKey()];

        // Viajó desde Cochabamba, y lo que pagó el remitente entró en la caja de allá
        $viajo = $this->paquete(['costo_almacenaje' => 3], $entregado);
        Movimiento::create(['tipo' => 'registro', 'package_id' => $viajo->id, 'sucursal_id' => $this->cochabamba->getKey(), 'monto' => 3, 'metodo' => 'efectivo']);

        // Se marcó por error que pagó el remitente, se quitó, y pagó el destinatario al retirar
        $quitado = $this->paquete(['costo_almacenaje' => 5], ['sucursal_id' => $this->quillacollo->getKey()]);
        PagoRemitente::cobrar($quitado, 'efectivo');
        $this->assertTrue(PagoRemitente::quitar($quitado));
        Movimiento::create(['tipo' => 'registro', 'package_id' => $quitado->id, 'monto' => 5, 'metodo' => 'qr']);
        $quitado->fresh()->forceFill($entregado)->save();

        $this->assertSame([
            ['monto' => 3.0, 'paquetes' => 1, 'cobrado' => 3.0],
            ['monto' => 5.0, 'paquetes' => 1, 'cobrado' => 5.0],
        ], InformeCaja::generar('2026-12-01', '2026-12-31')['paquetes_por_cobrado']->all());
    }

    /** Lo que encontró la revisión del 21 de diciembre: las salidas no son cobros, y cada caja cuenta contra su cierre. */
    public function test_las_salidas_no_bajan_lo_cobrado_en_inicio_ni_en_caja_ahora(): void
    {
        $this->caja($this->cochabamba);
        $this->cobro($this->cochabamba, 100);
        $this->cobro($this->cochabamba, 50, 'qr');
        \App\Services\SalidasCaja::anotar('gasto', 30, 'efectivo', 'Pasajes', 'transporte');
        \App\Services\SalidasCaja::anotar('gasto', 20, 'qr', 'Internet', 'servicios');

        // Inicio: lo cobrado es lo cobrado
        $ingresos = \App\Services\ResumenNegocio::ingresos(today(), today());
        $this->assertSame(150.0, (float) $ingresos['total']);

        // Caja ahora: el total cobrado tampoco las resta; lo que tendría que haber, sí
        $ahora = CajaAhora::ahora();
        $this->assertSame(150.0, $ahora['total']);
        $this->assertSame(30.0, $ahora['qr']);
        $this->assertSame(70.0, $ahora['en_caja']);

        // En el Excel, la fecha de cada salida se lee como fecha
        $hoja = collect((new InformeContador('2026-12-01', '2026-12-31'))->sheets())->first(fn ($h) => $h->title() === 'Salidas');
        $this->assertContains('21/12/2026 10:00', collect($hoja->array())->pluck(0)->all());
    }

    public function test_lo_sin_cerrar_de_inicio_es_de_cada_caja_contra_su_cierre(): void
    {
        $this->activarQuillacollo();
        // Quillacollo cobra primero y no cierra; Cochabamba cobra después y cierra
        $this->caja($this->quillacollo);
        $this->cobro($this->quillacollo, 7);
        $this->caja($this->cochabamba);
        $this->cobro($this->cochabamba, 10);
        Livewire::test(ListCierres::class)->callAction('cerrar_caja', data: ['fondo_inicial' => 0, 'contado' => 10, 'retiro' => 0])->assertHasNoActionErrors();

        // El general, en «Todas», ve lo de Quillacollo sin cerrar
        $this->actingAs($this->usuario('admin'));
        Sucursales::olvidarFiltro();
        $atencion = \App\Services\ResumenNegocio::atencion(today(), today());
        $this->assertSame(1, $atencion['sin_cerrar_n']);
        $this->assertSame(7.0, $atencion['sin_cerrar_efectivo']);
    }

    public function test_mirando_todas_no_se_anota_el_cambio_de_ninguna_caja(): void
    {
        $this->activarQuillacollo();
        $this->actingAs($this->usuario('admin'));
        Sucursales::olvidarFiltro();

        Livewire::test(PaginaCajaAhora::class)
            ->assertActionHidden('anotarCambio')
            ->call('mountAction', 'anotarCambio')
            ->assertSet('mountedActions', []);
        $this->assertNull(\App\Models\Ajuste::obtener(CajaAhora::CLAVE_CAMBIO));
    }
}
