<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Filament\Resources\PackageResource\Pages\ListPackages;
use App\Jobs\EnviarAvisoWhatsapp;
use App\Jobs\EnviarComprobanteRemitente;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\Vendedor;
use App\Services\Casilleros;
use App\Services\DevolucionesVendedora;
use App\Services\PaquetesSinRecoger;
use App\Services\PlazoCustodia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Devoluciones a la vendedora (5 de diciembre, a pedido de Franz): un cliente deja un producto para devolvérselo a su
 * vendedora. Sin costo, sin plantilla de WhatsApp, al lugar DEVOLUCIONES, con su talón y su comprobante impresos, y
 * «Avisar a la vendedora» desde el WhatsApp de la oficina.
 */
class DevolucionesVendedoraTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function registrar(array $paquete = []): void
    {
        $pagina = Livewire::test(CreatePackage::class);
        $clave = array_key_first($pagina->get('data.paquetes'));

        $pagina->fillForm([
            'es_devolucion' => true,
            'remitente_nombre' => 'Ana Cliente',
            'remitente_telefono' => '70011122',
            'paquetes' => [$clave => $paquete + [
                'destinatario_nombre' => 'Stiven Store',
                'destinatario_telefono' => '70001234',
                'descripcion' => 'Blusa talla M',
                'bultos' => 1,
                'costo_almacenaje' => 5,
                'estado_recepcion' => 'buen_estado',
                'ubicacion' => 'B4',
            ]],
            'comprobante_whatsapp' => true,
        ])->call('create')->assertHasNoFormErrors();
    }

    public function test_se_registra_sin_costo_sin_plantillas_y_en_devoluciones(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true]);
        Queue::fake();
        $this->actingAs($this->usuario('cajero'));

        $this->registrar();

        $p = Package::sole();
        $this->assertTrue($p->devolucion_vendedora);
        $this->assertEquals(0, (float) $p->costo_almacenaje);
        $this->assertSame(DevolucionesVendedora::LUGAR, $p->ubicacion);
        $this->assertSame('Stiven Store', $p->destinatario_nombre);

        // Ni el aviso a la vendedora ni el comprobante por WhatsApp, y nada a la caja
        Queue::assertNotPushed(EnviarAvisoWhatsapp::class);
        Queue::assertNotPushed(EnviarComprobanteRemitente::class);
        $this->assertNull($p->aviso_pedido_at);
        $this->assertSame(0, Movimiento::count());
        // Quien la deja no es un vendedor
        $this->assertSame(0, Vendedor::where('telefono', '+59170011122')->count());
    }

    public function test_avisar_a_la_vendedora_con_el_mensaje_y_anotarlo(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $this->registrar();
        $p = Package::sole();

        $mensaje = DevolucionesVendedora::mensaje($p);
        $this->assertStringStartsWith('Hola, Stiven Store. Le escribimos de Encarbox: su cliente Ana Cliente nos dejó «Blusa talla M» para devolvérselo.', $mensaje);
        $this->assertStringContainsString($p->codigo, $mensaje);
        $this->assertStringStartsWith('https://wa.me/59170001234?text=', DevolucionesVendedora::enlace($p));
        $this->assertSame(1, DevolucionesVendedora::cuantasPorAvisar());

        Livewire::test(ListPackages::class)
            ->assertTableActionVisible('avisarVendedora', $p)
            ->callTableAction('avisarVendedora', $p)
            ->assertNotified('Anotado: le avisaste a Stiven Store');

        $p->refresh();
        $this->assertNotNull($p->devolucion_avisada_at);
        $this->assertSame(0, DevolucionesVendedora::cuantasPorAvisar());
        $this->assertStringStartsWith('Le avisó ', DevolucionesVendedora::avisado($p));
        // La segunda vez no anota otra cosa
        $this->assertFalse(DevolucionesVendedora::anotarAviso($p, auth()->user()));
    }

    public function test_un_paquete_comun_no_lleva_el_boton(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $comun = $this->paquete();

        Livewire::test(ListPackages::class)->assertTableActionHidden('avisarVendedora', $comun);
    }

    public function test_no_cuenta_para_los_7_dias_ni_el_plazo_ni_fuera_de_los_casilleros(): void
    {
        Carbon::setTestNow('2026-11-01 10:00');
        $this->actingAs($this->usuario('cajero'));
        $this->registrar();
        Carbon::setTestNow('2026-12-05 10:00');

        $p = Package::sole();
        $this->assertFalse(PaquetesSinRecoger::lleva($p));
        $this->assertSame(0, PaquetesSinRecoger::cuantos());
        $this->assertFalse(PlazoCustodia::cumplio($p));
        $this->assertSame([], Casilleros::estado()['fuera']);
    }

    public function test_la_vendedora_lo_retira_sin_pagar(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $this->registrar();
        $p = Package::sole();

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $p->id)
            ->set('telefonoVerificacion', '70001234')
            ->set('cobroConfirmado', true)
            ->call('confirmarEntrega');

        $this->assertSame('entregado', $p->fresh()->estado);
        $this->assertEquals(0, (float) Movimiento::sum('monto'));
    }

    public function test_el_formulario_cambia_con_el_interruptor(): void
    {
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(CreatePackage::class)
            ->assertSee('Es una devolución a la vendedora')
            ->fillForm(['es_devolucion' => true])
            ->assertSee('Quien lo deja')
            ->assertSee('Vendedora (a quien se le devuelve)')
            ->assertDontSee('Tarifa de almacenaje');
    }
}
