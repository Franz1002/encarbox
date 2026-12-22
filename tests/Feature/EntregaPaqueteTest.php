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
 * Entregar un paquete: se verifica con el celular del destinatario, se cobra el almacenaje
 * (lo pagado por adelantado no se vuelve a cobrar) y todo queda en el libro de caja.
 */
class EntregaPaqueteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-17 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** La pantalla de Entregar paquete con ese paquete abierto. */
    private function entregar(Package $paquete)
    {
        return Livewire::test(EntregaPaquete::class)->call('seleccionar', $paquete->id);
    }

    public function test_con_el_celular_correcto_se_entrega_y_se_cobra(): void
    {
        $this->actingAs($cajero = $this->usuario('cajero'));
        $paquete = $this->paquete();

        $this->entregar($paquete)
            ->set('telefonoVerificacion', '70000001')
            ->set('cobroConfirmado', true)
            ->call('confirmarEntrega');

        $paquete->refresh();
        $this->assertSame('entregado', $paquete->estado);
        $this->assertSame($cajero->id, (int) $paquete->entregado_por);
        $this->assertSame('Cliente de prueba', $paquete->retirado_por);

        $caja = Movimiento::sole();
        $this->assertSame('registro', $caja->tipo);
        $this->assertSame('3.00', (string) $caja->monto);
        $this->assertSame('efectivo', $caja->metodo);
        $this->assertSame($cajero->id, $caja->user_id);
    }

    public function test_con_otro_celular_no_se_entrega(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete();

        $this->entregar($paquete)
            ->set('telefonoVerificacion', '70000002')
            ->set('cobroConfirmado', true)
            ->call('confirmarEntrega')
            ->assertNotified('El celular no coincide con el registrado. Verifica antes de entregar.');

        $this->assertSame('pendiente', $paquete->fresh()->estado);
        $this->assertSame(0, Movimiento::count());
    }

    public function test_se_ve_el_celular_registrado_para_comparar(): void
    {
        // A pedido de Franz (28 de noviembre): el cliente a veces dicta otro número suyo. El registrado se ve arriba del
        // campo para comparar; igual hay que escribir el correcto para entregar
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete(['destinatario_telefono' => '+59170012345']);

        $this->entregar($paquete)
            ->assertSeeHtml('data-celular-registrado')
            ->assertSee('Registrado:')
            ->assertSee('70012345')
            ->set('telefonoVerificacion', '70000002')
            ->set('cobroConfirmado', true)
            ->call('confirmarEntrega')
            ->assertNotified('El celular no coincide con el registrado. Verifica antes de entregar.');

        $this->assertSame('pendiente', $paquete->fresh()->estado);
    }

    public function test_sin_marcar_el_cobro_no_se_entrega(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete();

        $this->entregar($paquete)
            ->set('telefonoVerificacion', '70000001')
            ->call('confirmarEntrega');

        $this->assertSame('pendiente', $paquete->fresh()->estado);
        $this->assertSame(0, Movimiento::count());
    }

    public function test_si_retira_otra_persona_se_anotan_su_nombre_y_su_carnet(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete();

        $this->entregar($paquete)
            ->set('telefonoVerificacion', '70000001')
            ->set('cobroConfirmado', true)
            ->set('quienRetira', 'otro')
            ->call('confirmarEntrega')
            ->assertNotified('Si retira otra persona, anota su nombre y su carnet');
        $this->assertSame('pendiente', $paquete->fresh()->estado);

        $this->entregar($paquete)
            ->set('telefonoVerificacion', '70000001')
            ->set('cobroConfirmado', true)
            ->set('quienRetira', 'otro')
            ->set('retiraNombre', 'Ana Pérez')
            ->set('retiraCi', '1234567')
            ->call('confirmarEntrega');

        $paquete->refresh();
        $this->assertSame('entregado', $paquete->estado);
        $this->assertSame('Ana Pérez', $paquete->retirado_por);
        $this->assertSame('1234567', $paquete->retirado_por_ci);
    }

    public function test_despues_de_una_semana_se_cobra_el_recargo(): void
    {
        $this->actingAs($this->usuario('cajero'));
        // 9 días: dos períodos, Bs 3 + Bs 3
        $paquete = $this->paquete([], ['created_at' => now()->subDays(9)]);

        $this->entregar($paquete)
            ->set('telefonoVerificacion', '+591 70000001')
            ->set('cobroConfirmado', true)
            ->call('confirmarEntrega');

        $this->assertSame('entregado', $paquete->fresh()->estado);
        $caja = Movimiento::orderBy('id')->get();
        $this->assertSame(['registro', 'recargo'], $caja->pluck('tipo')->all());
        $this->assertSame(6.0, round($caja->sum('monto'), 2));
    }

    public function test_un_domicilio_pagado_no_se_vuelve_a_cobrar(): void
    {
        // Caja cobra y confirma el pago; lo lleva y lo entrega el repartidor (permisos del 17 de noviembre)
        $this->actingAs($this->usuario('cajero'));
        $repartidor = $this->usuario('repartidor');
        $paquete = $this->paquete([], ['domicilio' => true, 'domicilio_estado' => 'solicitado']);
        CobroDomicilio::cobrar($paquete, 15);
        CobroDomicilio::confirmarPago($paquete->fresh(), now());
        $paquete->forceFill(['domicilio_estado' => 'en_ruta', 'domicilio_repartidor_id' => $repartidor->id])->save();
        $enCaja = Movimiento::count();

        $this->actingAs($repartidor);
        $this->entregar($paquete)
            ->set('telefonoVerificacion', '70000001')
            ->call('confirmarEntrega');

        $paquete->refresh();
        $this->assertSame('entregado', $paquete->estado);
        $this->assertSame('entregado', $paquete->domicilio_estado);
        $this->assertSame($repartidor->id, (int) $paquete->domicilio_repartidor_id);
        $this->assertSame($enCaja, Movimiento::count(), 'no entra nada más a la caja: ya se pagó por QR');
    }

    public function test_un_paquete_entregado_no_se_entrega_dos_veces(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete(['estado' => 'entregado']);

        $this->entregar($paquete)
            ->set('telefonoVerificacion', '70000001')
            ->set('cobroConfirmado', true)
            ->call('confirmarEntrega')
            ->assertNotified('Este paquete ya fue entregado anteriormente');

        $this->assertSame(0, Movimiento::count());
    }

    /** Con la pantalla abierta, otra persona lo devuelve o lo da por abandonado: se entregaba y se cobraba igual (22 de diciembre). */
    public function test_uno_que_ya_se_devolvio_o_se_dio_por_abandonado_no_se_entrega_ni_se_cobra(): void
    {
        foreach (['devuelto' => 'se devolvió al remitente', 'abandonado' => 'se dio por abandonado'] as $estado => $texto) {
            $this->actingAs($this->usuario('cajero'));
            $p = $this->paquete(['destinatario_telefono' => '+59170000001']);
            $pagina = \Livewire\Livewire::test(\App\Filament\Pages\EntregaPaquete::class)->set('busqueda', $p->codigo)->call('buscar');
            $p->forceFill(['estado' => $estado])->save();

            $pagina->set('telefonoVerificacion', '70000001')->set('metodoCobro', 'efectivo')->set('cobroConfirmado', true)->call('confirmarEntrega');
            $aviso = collect(session('filament.notifications'))->last();
            $this->assertStringContainsString($texto, ($aviso['title'] ?? '') . ' ' . ($aviso['body'] ?? ''));

            $this->assertSame($estado, $p->fresh()->estado);
            $this->assertSame(0, \App\Models\Movimiento::where('package_id', $p->id)->count());
        }
    }
}
