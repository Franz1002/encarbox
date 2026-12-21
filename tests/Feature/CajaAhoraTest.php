<?php

namespace Tests\Feature;

use App\Filament\Pages\CajaAhora as Pagina;
use App\Filament\Resources\CierreCajaResource\Pages\ListCierres;
use App\Models\Ajuste;
use App\Models\Bitacora;
use App\Models\CierreCaja;
use App\Models\Movimiento;
use App\Services\CajaAhora;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * «Caja ahora» (App\Services\CajaAhora, 2 de diciembre): cuánto tendría que haber en efectivo, por QR y de cambio,
 * contado desde el último cierre de caja. Lo que eligió Franz: en el menú Caja y el cambio anotado ahí mismo hasta el
 * primer cierre. La ven administradores y caja (primero fue solo de administradores; ese mismo día pidió que todos
 * vean lo mismo), y el cambio lo anota un administrador.
 */
class CajaAhoraTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** Un cobro en el libro, «en» el momento en que habría pasado. */
    private function cobro(string $cuando, float $monto, string $metodo, string $tipo = 'registro'): Movimiento
    {
        return Movimiento::create([
            'fecha' => Carbon::parse($cuando),
            'tipo' => $tipo,
            'monto' => $monto,
            'metodo' => $metodo,
            'concepto' => Movimiento::TIPOS[$tipo],
        ]);
    }

    /** Lo de una oficina que todavía no hizo ningún cierre: efectivo Bs 19 y QR Bs 27 en 8 movimientos, 2 del 2 de diciembre. */
    private function cobrosSinCierre(): void
    {
        $this->cobro('2026-11-19 19:35', 3, 'efectivo');
        $this->cobro('2026-11-20 10:10', 18, 'qr', 'domicilio');
        $this->cobro('2026-11-21 11:00', 5, 'efectivo');
        $this->cobro('2026-11-24 16:20', 20, 'efectivo', 'domicilio');
        // Una devolución y una corrección: van en negativo y se restan solas
        $this->cobro('2026-11-25 09:05', -15, 'efectivo', 'domicilio');
        $this->cobro('2026-11-25 09:30', -3, 'qr', 'ajuste');
        $this->cobro('2026-12-02 10:00', 6, 'efectivo');
        $this->cobro('2026-12-02 11:30', 12, 'qr', 'domicilio');
    }

    public function test_sin_cobros_ni_cambio(): void
    {
        $this->actingAs($this->usuario('admin'));

        $caja = CajaAhora::ahora();

        $this->assertFalse($caja['hay_cierre']);
        $this->assertSame('Todavía no hay cobros en el libro de caja.', $caja['desde']);
        $this->assertSame(0.0, $caja['efectivo']);
        $this->assertSame(0.0, $caja['qr']);
        $this->assertNull($caja['cambio']);
        $this->assertSame(0.0, $caja['en_caja']);
        $this->assertSame(0, $caja['hoy']['movimientos']);

        Livewire::test(Pagina::class)
            ->assertSee(['Todavía no hay cobros en el libro de caja.', 'Todavía no está anotado.', 'Hoy:', 'todavía no se cobró nada.'])
            ->assertActionVisible('anotarCambio')
            ->assertActionHasLabel('anotarCambio', 'Anotar el cambio');
    }

    public function test_antes_del_primer_cierre_cuenta_desde_el_primer_cobro(): void
    {
        Carbon::setTestNow('2026-12-02 15:00:00');
        $this->actingAs($this->usuario('admin'));
        $this->cobrosSinCierre();

        $caja = CajaAhora::ahora();

        $this->assertFalse($caja['hay_cierre']);
        $this->assertSame('Desde el primer cobro, el 19 de noviembre. Todavía no se hizo ningún cierre de caja.', $caja['desde']);
        $this->assertSame(8, $caja['movimientos']);
        // 3 + 5 + 20 − 15 + 6
        $this->assertSame(19.0, $caja['efectivo']);
        // 18 − 3 + 12
        $this->assertSame(27.0, $caja['qr']);
        $this->assertSame(46.0, $caja['total']);
        $this->assertNull($caja['cambio']);
        // Sin el cambio anotado, en la caja se cuenta solo el efectivo
        $this->assertSame(19.0, $caja['en_caja']);
        $this->assertSame(['efectivo' => 6.0, 'qr' => 12.0, 'movimientos' => 2], $caja['hoy']);

        Livewire::test(Pagina::class)->assertSeeHtmlInOrder([
            'Desde el primer cobro, el 19 de noviembre.',
            'Actualizado a las 15:00.',
            'Efectivo', 'Bs 19',
            'QR', 'Bs 27',
            'Cambio', 'Todavía no está anotado.',
            'En la caja tendría que haber', 'Es solo el efectivo: falta sumarle el cambio.', 'Bs 19',
            'Total cobrado:', 'Bs 46 (efectivo más QR), en 8 movimientos.',
            'Hoy:', 'Bs 6 en efectivo y Bs 12 por QR, en 2 movimientos.',
        ]);
    }

    public function test_el_administrador_anota_el_cambio_y_queda_en_la_bitacora(): void
    {
        Carbon::setTestNow('2026-12-02 15:00:00');
        $this->actingAs($this->usuario('admin', ['name' => 'Franz Rojas']));
        $this->cobrosSinCierre();

        Livewire::test(Pagina::class)
            ->callAction('anotarCambio', data: ['monto' => 200])
            ->assertHasNoActionErrors()
            ->assertNotified('Cambio anotado: Bs 200')
            // Después de una acción, assertSeeInOrder miraría el JSON de la respuesta, con los acentos escapados
            ->assertSeeHtmlInOrder([
                'Cambio', 'Bs 200', 'Lo anotó Franz Rojas hoy. Vale hasta el primer cierre de caja.',
                'En la caja tendría que haber', 'El efectivo más el cambio.', 'Bs 219',
            ])
            ->assertActionHasLabel('anotarCambio', 'Corregir el cambio');

        $this->assertSame(200.0, CajaAhora::cambioAnotado());

        $caja = CajaAhora::ahora();
        $this->assertSame(200.0, $caja['cambio']);
        $this->assertSame(219.0, $caja['en_caja']);
        // El cambio no es plata cobrada
        $this->assertSame(46.0, $caja['total']);

        $anotada = Bitacora::query()->sole();
        $this->assertSame('ajustes', $anotada->area);
        $this->assertSame('Anotó el cambio de la caja', $anotada->descripcion);
        $this->assertSame(['Cambio: Bs 200'], $anotada->lineas());

        // Al otro día lo corrige: la bitácora dice de cuánto a cuánto
        Carbon::setTestNow('2026-12-03 09:00:00');

        Livewire::test(Pagina::class)
            ->mountAction('anotarCambio')
            ->assertActionDataSet(['monto' => 200.0])
            ->setActionData(['monto' => '250.50'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSee(['Bs 250.50', 'Lo anotó Franz Rojas hoy.']);

        $this->assertSame(250.5, CajaAhora::cambioAnotado());
        $this->assertSame(['Cambio: Bs 200 → Bs 250.50'], Bitacora::query()->latest('id')->first()->lineas());
        $this->assertSame('Corrigió el cambio de la caja', Bitacora::query()->latest('id')->first()->descripcion);

        // Guardar el mismo monto no anota nada más
        Livewire::test(Pagina::class)->callAction('anotarCambio', data: ['monto' => 250.5])->assertHasNoActionErrors();

        $this->assertSame(2, Bitacora::query()->count());
    }

    public function test_el_cambio_tiene_que_ser_un_monto_que_tenga_sentido(): void
    {
        $this->actingAs($this->usuario('admin'));

        Livewire::test(Pagina::class)
            ->callAction('anotarCambio', data: ['monto' => null])
            ->assertHasActionErrors(['monto' => 'required']);

        Livewire::test(Pagina::class)
            ->callAction('anotarCambio', data: ['monto' => -5])
            ->assertHasActionErrors(['monto']);

        // 20000 por 200: un cero de más
        Livewire::test(Pagina::class)
            ->callAction('anotarCambio', data: ['monto' => CajaAhora::CAMBIO_MAXIMO + 1])
            ->assertHasActionErrors(['monto']);

        $this->assertNull(CajaAhora::cambioAnotado());
        $this->assertSame(0, Bitacora::query()->count());

        // Bs 0 de cambio también vale: una caja que empieza vacía
        Livewire::test(Pagina::class)->callAction('anotarCambio', data: ['monto' => 0])->assertHasNoActionErrors();

        $this->assertSame(0.0, CajaAhora::cambioAnotado());
    }

    public function test_despues_de_un_cierre_cuenta_desde_ahi_y_el_cambio_es_lo_que_quedo_en_la_caja(): void
    {
        Carbon::setTestNow('2026-12-01 19:05:00');
        $this->actingAs($this->usuario('admin', ['name' => 'Ana Pérez']));
        $this->cobrosSinCierre();
        CajaAhora::anotarCambio(200);

        // Cierra con todo lo de hasta ahí: contó Bs 219, retiró Bs 69 y dejó Bs 150 de cambio
        $cierre = CierreCaja::create([
            'desde_id' => 0,
            'hasta_id' => (int) Movimiento::max('id'),
            'fondo_inicial' => 200,
            'efectivo_cobrado' => 19,
            'efectivo_esperado' => 219,
            'efectivo_contado' => 219,
            'retiro' => 69,
            'fondo_final' => 150,
            'qr_esperado' => 27,
        ]);

        Carbon::setTestNow('2026-12-02 15:00:00');

        $caja = CajaAhora::ahora();

        $this->assertTrue($caja['hay_cierre']);
        $this->assertSame('Sin cobros desde el último cierre de caja, ayer a las 19:05 (lo hizo Ana Pérez).', $caja['desde']);
        $this->assertSame(0.0, $caja['efectivo']);
        $this->assertSame(0.0, $caja['qr']);
        // Ya no vale lo anotado a mano (Bs 200): manda lo que quedó en la caja en el cierre
        $this->assertSame(150.0, $caja['cambio']);
        $this->assertSame('Lo que quedó en la caja en el último cierre.', $caja['cambio_de']);
        $this->assertSame(150.0, $caja['en_caja']);

        // Lo que se cobra después del cierre
        $this->cobro('2026-12-02 15:10', 10, 'efectivo');
        $this->cobro('2026-12-02 15:20', 5, 'qr', 'domicilio');
        $this->cobro('2026-12-02 15:30', 3.5, 'efectivo', 'recargo');

        $caja = CajaAhora::ahora();

        $this->assertSame('Desde el último cierre de caja, ayer a las 19:05 (lo hizo Ana Pérez).', $caja['desde']);
        $this->assertSame(3, $caja['movimientos']);
        $this->assertSame(13.5, $caja['efectivo']);
        $this->assertSame(5.0, $caja['qr']);
        $this->assertSame(163.5, $caja['en_caja']);

        // El cambio ya no se anota a mano: ni el botón ni el servicio
        Livewire::test(Pagina::class)
            ->assertActionHidden('anotarCambio')
            ->assertDontSee('Anotar el cambio')
            ->assertSeeHtmlInOrder(['Efectivo', 'Bs 13.50', 'QR', 'Bs 5', 'Cambio', 'Bs 150', 'En la caja tendría que haber', 'Bs 163.50']);

        $this->assertFalse(CajaAhora::seAnotaElCambio());
        $this->assertFalse(CajaAhora::anotarCambio(300));
        $this->assertSame(200.0, CajaAhora::cambioAnotado());
        $this->assertSame($cierre->id, CierreCaja::ultimo()->id);
    }

    public function test_dice_lo_mismo_que_va_a_dar_el_cierre_como_esperado(): void
    {
        Carbon::setTestNow('2026-12-02 15:00:00');
        $this->actingAs($this->usuario('admin'));
        $this->cobrosSinCierre();
        CajaAhora::anotarCambio(200);

        $caja = CajaAhora::ahora();

        $cierre = CierreCaja::calcularDesdeEstado([
            'hasta_id' => (int) Movimiento::max('id'),
            'fondo_inicial' => 200,
            'contado' => 219,
            'retiro' => 0,
        ]);

        $this->assertSame($cierre['efectivo_esperado'], $caja['en_caja']);
        $this->assertSame($cierre['efectivo_cobrado'], $caja['efectivo']);
        $this->assertSame($cierre['qr_esperado'], $caja['qr']);
        $this->assertSame(0.0, $cierre['diferencia']);
    }

    public function test_el_primer_cierre_trae_escrito_el_cambio_anotado(): void
    {
        Carbon::setTestNow('2026-12-02 15:00:00');
        $this->actingAs($this->usuario('admin'));
        $this->cobrosSinCierre();
        CajaAhora::anotarCambio(200);

        // Lo cierra caja, que no anota el cambio: el fondo ya viene con los Bs 200
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(ListCierres::class)
            ->mountAction('cerrar_caja')
            ->assertActionDataSet(['fondo_inicial' => 200.0])
            ->assertSee('Viene con lo que anotó un administrador')
            ->setActionData(['contado' => 219, 'retiro' => 69])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Caja cerrada');

        $cierre = CierreCaja::query()->sole();

        $this->assertSame('200.00', (string) $cierre->fondo_inicial);
        $this->assertSame('219.00', (string) $cierre->efectivo_esperado);
        $this->assertSame('0.00', (string) $cierre->diferencia);
        $this->assertSame('150.00', (string) $cierre->fondo_final);

        // Desde ahí, «Caja ahora» sigue con lo que quedó en la caja
        $this->assertSame(150.0, CajaAhora::ahora()['cambio']);
    }

    public function test_sin_cambio_anotado_el_primer_cierre_lo_pide_como_antes(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $this->cobro(now()->toDateTimeString(), 3, 'efectivo');

        Livewire::test(ListCierres::class)
            ->mountAction('cerrar_caja')
            ->assertActionDataSet(['fondo_inicial' => null])
            ->assertDontSee('Viene con lo que anotó un administrador')
            ->assertSee('Solo se pide la primera vez.');
    }

    public function test_el_administrador_la_abre(): void
    {
        $this->actingAs($this->usuario('admin'));

        $this->get('/admin/caja-ahora')->assertOk()->assertSeeInOrder([
            'Caja ahora',
            'Lo que tendría que haber en este momento, según el libro de caja.',
            'En la caja tendría que haber',
            'Cierre de caja',
            'Libro de caja',
        ]);

        // En el menú, en Caja y arriba de «Cierre de caja»; desde el 21 de diciembre (el menú nuevo), con el Libro de caja
        $caja = collect(filament()->getNavigation())->first(fn ($grupo): bool => $grupo->getLabel() === 'Caja');

        $this->assertSame(['Caja ahora', 'Cierre de caja', 'Libro de caja'], collect($caja->getItems())->map->getLabel()->values()->all());
    }

    public function test_caja_la_ve_igual_pero_el_cambio_lo_anota_un_administrador(): void
    {
        Carbon::setTestNow('2026-12-02 15:00:00');
        $this->actingAs($this->usuario('cajero'));
        $this->cobrosSinCierre();

        $this->get('/admin/caja-ahora')->assertOk()->assertSee(['Caja ahora', 'En la caja tendría que haber']);

        // Los mismos números que ve el administrador; del cambio, solo que falta y quién lo anota
        Livewire::test(Pagina::class)
            ->assertSeeHtmlInOrder(['Efectivo', 'Bs 19', 'QR', 'Bs 27', 'Cambio', 'Todavía no está anotado.', 'Lo anota un administrador.'])
            ->assertDontSee('Anotar el cambio')
            ->assertActionHidden('anotarCambio');

        // Ya anotado por un administrador, caja lo ve sumado
        $this->actingAs($this->usuario('admin', ['name' => 'Franz Rojas']));
        CajaAhora::anotarCambio(200);
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(Pagina::class)
            ->assertSeeHtmlInOrder(['Cambio', 'Bs 200', 'Lo anotó Franz Rojas hoy.', 'En la caja tendría que haber', 'Bs 219'])
            ->assertDontSee('Corregir el cambio')
            ->assertActionHidden('anotarCambio');
    }

    public function test_caja_la_tiene_en_su_menu(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $this->get('/admin/cierre-cajas')->assertOk();

        $caja = collect(filament()->getNavigation())->first(fn ($grupo): bool => $grupo->getLabel() === 'Caja');

        // Desde el 21 de diciembre (el menú nuevo), con el Libro de caja
        $this->assertSame(['Caja ahora', 'Cierre de caja', 'Libro de caja'], collect($caja->getItems())->map->getLabel()->values()->all());
    }

    public function test_el_repartidor_no_la_ve(): void
    {
        $this->actingAs($this->usuario('repartidor'));

        $this->get('/admin/caja-ahora')->assertForbidden();
    }

    public function test_con_la_ventana_del_cambio_abierta_quien_pasa_a_caja_ya_no_lo_anota(): void
    {
        $admin = $this->usuario('admin');
        $this->actingAs($admin);
        $this->cobro(now()->toDateTimeString(), 3, 'efectivo');

        $pagina = Livewire::test(Pagina::class)->mountAction('anotarCambio')->setActionData(['monto' => 200]);

        // Le cambian el rol con la ventana ya abierta: «Guardar» no anota nada
        $admin->syncRoles(['cajero']);
        $admin->unsetRelation('roles');

        $pagina->call('callMountedAction');

        $this->assertNull(Ajuste::obtener(CajaAhora::CLAVE_CAMBIO));
        $this->assertSame(0, Bitacora::query()->count());

        // La página la sigue viendo, como caja
        Livewire::test(Pagina::class)->assertOk()->assertActionHidden('anotarCambio');
    }

    public function test_con_la_pagina_abierta_quien_pasa_a_repartidor_ya_no_la_mira(): void
    {
        $admin = $this->usuario('admin');
        $this->actingAs($admin);
        $this->cobro(now()->toDateTimeString(), 3, 'efectivo');

        $pagina = Livewire::test(Pagina::class)->assertSee('En la caja tendría que haber');

        $admin->syncRoles(['repartidor']);
        $admin->unsetRelation('roles');

        // La página se actualiza sola cada minuto: desde ahí ya no le muestra los números
        $pagina->call('$refresh')->assertForbidden();
        Livewire::test(Pagina::class)->assertForbidden();
    }

    public function test_un_monto_negativo_se_escribe_con_su_signo(): void
    {
        // Más devoluciones que cobros desde el último cierre: pasa, y no tiene que verse como un guion suelto
        $this->assertSame('Bs −10', CajaAhora::bs(-10));
        $this->assertSame('Bs −10.50', CajaAhora::bs(-10.5));
        $this->assertSame('Bs 0', CajaAhora::bs(-0.001));
        $this->assertSame('Bs 174', CajaAhora::bs(174));
        $this->assertSame('Bs 18.50', CajaAhora::bs(18.5));
    }
}
