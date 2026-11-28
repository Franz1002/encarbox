<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Filament\Pages\MiRuta;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\User;
use App\Services\CobroDomicilio;
use App\Services\QrCobro;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Cobrar en la puerta (28 de noviembre, a pedido de Franz): un domicilio con el cobro enviado y sin pagar se entrega
 * cobrándolo al cliente en ese momento, en efectivo o por QR, con el QR de cobro en la pantalla. Lo hace el
 * administrador o el repartidor que lo lleva; el monto del domicilio es el que fijó el personal al cobrar.
 */
class CobrarEnLaPuertaTest extends TestCase
{
    use RefreshDatabase;

    private User $repartidor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repartidor = $this->usuario('repartidor', ['name' => 'Juan Repartidor']);
    }

    /** Un domicilio con el cobro enviado (Bs 15 + almacenaje), sin pagar, asignado a quien se diga. */
    private function sinPagar(?User $de, string $telefono = '+59170000001'): Package
    {
        $paquete = $this->paquete(['destinatario_telefono' => $telefono, 'costo_almacenaje' => 3], [
            'domicilio' => true,
            'domicilio_estado' => 'solicitado',
            'domicilio_lat' => -17.39,
            'domicilio_lng' => -66.16,
            'domicilio_direccion' => 'Av. Ayacucho',
        ]);

        CobroDomicilio::cobrar($paquete, 15);

        $paquete->forceFill(['domicilio_repartidor_id' => $de?->id, 'domicilio_repartidor' => $de?->name])->save();

        return $paquete->fresh();
    }

    public function test_el_repartidor_entrega_su_domicilio_sin_pagar_cobrandolo_por_qr(): void
    {
        $paquete = $this->sinPagar($this->repartidor);
        $this->assertSame('esperando_pago', $paquete->domicilio_estado);
        $this->actingAs($this->repartidor);

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->assertSet('paquete.id', $paquete->id)
            // El monto del domicilio no lo cambia él: se cobra lo que fijó el personal
            ->set('domicilioMonto', '1')
            ->set('metodoCobro', 'qr')
            ->set('cobroConfirmado', true)
            ->set('telefonoVerificacion', '70000001')
            ->call('confirmarEntrega')
            ->assertNotified('Paquete entregado correctamente');

        $paquete->refresh();
        $this->assertSame('entregado', $paquete->estado);
        $this->assertSame('entregado', $paquete->domicilio_estado);
        $this->assertSame('qr', $paquete->metodo_pago_entrega);
        $this->assertSame($this->repartidor->id, (int) $paquete->entregado_por);

        $domicilio = Movimiento::where('tipo', 'domicilio')->sole();
        $this->assertEquals(15, (float) $domicilio->monto);
        $this->assertSame('qr', $domicilio->metodo);
        $this->assertSame('Entrega a domicilio, cobrada al entregar (lo llevó Juan Repartidor)', $domicilio->concepto);
        $this->assertSame(18.0, round((float) Movimiento::sum('monto'), 2));

        // Entregado: ya no está «esperando el pago» ni avisa que el cobro vence
        $this->assertNull(CobroDomicilio::alerta($paquete));
        $this->assertFalse(CobroDomicilio::seCobraEnLaPuerta($paquete));
    }

    public function test_en_efectivo_tambien_y_sin_marcar_que_cobro_no_entrega(): void
    {
        $paquete = $this->sinPagar($this->repartidor);
        $this->actingAs($this->repartidor);

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->set('telefonoVerificacion', '70000001')
            ->call('confirmarEntrega')
            ->assertNotified('Cobra Bs 18.00 y márcalo antes de entregar');
        $this->assertSame('pendiente', $paquete->fresh()->estado);

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->set('metodoCobro', 'efectivo')
            ->set('cobroConfirmado', true)
            ->set('telefonoVerificacion', '70000001')
            ->call('confirmarEntrega');

        $this->assertSame('entregado', $paquete->fresh()->estado);
        $this->assertSame(['efectivo'], Movimiento::pluck('metodo')->unique()->values()->all());
    }

    public function test_el_repartidor_no_abre_el_sin_pagar_de_otro_ni_uno_sin_cobro(): void
    {
        $otro = $this->usuario('repartidor');
        $ajeno = $this->sinPagar($otro, '+59170000002');
        $sinCobro = $this->paquete(['destinatario_telefono' => '+59170000003'], [
            'domicilio' => true,
            'domicilio_estado' => 'solicitado',
            'domicilio_repartidor_id' => $this->repartidor->id,
        ]);
        $this->actingAs($this->repartidor);

        Livewire::test(EntregaPaquete::class)->call('seleccionar', $ajeno->id)->assertSet('paquete', null);
        Livewire::test(EntregaPaquete::class)->call('seleccionar', $sinCobro->id)->assertSet('paquete', null);
    }

    public function test_caja_no_cobra_en_la_puerta_porque_no_reparte(): void
    {
        $paquete = $this->sinPagar($this->repartidor);
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->set('cobroConfirmado', true)
            ->set('telefonoVerificacion', '70000001')
            ->call('confirmarEntrega');

        $this->assertSame('pendiente', $paquete->fresh()->estado);
    }

    public function test_el_administrador_lo_entrega_aunque_no_sea_suyo(): void
    {
        $paquete = $this->sinPagar($this->repartidor);
        $admin = $this->usuario('admin');
        $this->actingAs($admin);

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->set('domicilioRepartidorId', (string) $admin->id)
            ->set('metodoCobro', 'qr')
            ->set('cobroConfirmado', true)
            ->set('telefonoVerificacion', '70000001')
            ->call('confirmarEntrega');

        $this->assertSame('entregado', $paquete->fresh()->estado);
    }

    public function test_mi_ruta_ofrece_entregar_y_cobrar(): void
    {
        $paquete = $this->sinPagar($this->repartidor);
        $this->actingAs($this->repartidor);

        $paradas = collect(Livewire::test(MiRuta::class)->instance()->cargar(now()->toDateString()));
        $parada = $paradas->firstWhere('id', $paquete->id);

        $this->assertNotNull($parada['entregar']);
        $this->assertSame('Entregar y cobrar Bs 18', $parada['entregar_texto']);
    }

    public function test_con_qr_elegido_la_pantalla_muestra_el_qr_de_cobro_y_el_repartidor_lo_puede_ver(): void
    {
        Storage::fake('local');
        $this->actingAs($this->usuario('admin'));
        QrCobro::guardar(UploadedFile::fake()->image('qr.png', 400, 400));

        $paquete = $this->sinPagar($this->repartidor);
        $this->actingAs($this->repartidor);

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->assertDontSee('eb-qr-puerta__img', false)
            ->set('metodoCobro', 'qr')
            ->assertSee('eb-qr-puerta__img', false)
            ->assertSee('Antes de entregar, mira su comprobante')
            ->assertSee('Ya me pagó Bs. 18.00 por QR');

        $this->get(QrCobro::url())->assertOk();
    }
}
