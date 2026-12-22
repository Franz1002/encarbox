<?php

namespace Tests\Feature;

use App\Filament\Resources\WhatsappBajaResource;
use App\Filament\Resources\WhatsappBajaResource\Pages\ListWhatsappBajas;
use App\Models\Bitacora;
use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Services\BajasWhatsapp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** WhatsApp → «No quieren avisos» (App\Services\BajasWhatsapp, 22 de diciembre, a pedido de Franz). */
class BajasWhatsappTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['encarbox.whatsapp_api_enabled' => true, 'services.whatsapp.token' => 'x', 'services.whatsapp.phone_number_id' => '1']);
        $n = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$n) {
            $n++;

            return Http::response(['id' => 'archivo-' . $n, 'messages' => [['id' => 'wamid.' . $n]]]);
        }]);
        $this->actingAs($this->usuario('admin'));
    }

    private function baja(string $telefono = '59170000001'): WhatsappBaja
    {
        return WhatsappBaja::create(['telefono' => $telefono, 'origen' => 'boton']);
    }

    private function avisos(Package $paquete): int
    {
        return WhatsappMensaje::where('package_id', $paquete->id)->where('direccion', 'saliente')->where('estado', '!=', 'failed')->count();
    }

    public function test_se_quita_y_le_llega_el_codigo_del_paquete_nuevo(): void
    {
        $viejo = $this->paquete(['destinatario_telefono' => '+59170000001'], ['estado' => 'entregado']);
        $nuevo = $this->paquete(['destinatario_telefono' => '+59170000001', 'destinatario_nombre' => 'María Prueba']);
        $sinPaquete = $this->baja('59170000002');
        $baja = $this->baja();
        $ultima = $this->baja('59170000003');

        Livewire::test(ListWhatsappBajas::class)
            // La que tiene un paquete esperando, primero
            ->assertCanSeeTableRecords([$baja, $ultima, $sinPaquete], inOrder: true)
            ->assertSee(['María Prueba', $nuevo->codigo])
            ->assertDontSee($viejo->codigo)
            ->mountTableAction('volver', $baja)
            ->assertTableActionDataSet(['motivo' => 'otro_paquete', 'enviar' => true])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified('Aviso enviado');

        $this->assertFalse(WhatsappBaja::estaDeBaja('+59170000001'));
        $this->assertSame([1, 0], [$this->avisos($nuevo), $this->avisos($viejo)]);
        $this->assertSame(2, WhatsappBaja::count());

        $bitacora = Bitacora::query()->latest('id')->first();
        $this->assertSame('Quitó el «No deseo avisos» de un cliente', $bitacora->descripcion);
        $this->assertContains('Motivo: Tiene otro paquete', $bitacora->lineas());
    }

    public function test_por_error_sin_repetir_un_aviso_que_ya_llego(): void
    {
        $paquete = $this->paquete(['destinatario_telefono' => '+59170000001']);
        WhatsappMensaje::create(['direccion' => 'saliente', 'telefono' => '59170000001', 'tipo' => 'template', 'plantilla' => config('encarbox.whatsapp_plantillas.aviso_con_pdf'), 'estado' => 'read', 'package_id' => $paquete->id]);
        $baja = $this->baja();

        $this->assertCount(1, BajasWhatsapp::esperando($baja));
        $this->assertCount(0, BajasWhatsapp::sinAviso($baja));

        Livewire::test(ListWhatsappBajas::class)
            ->callTableAction('volver', $baja, data: ['motivo' => 'por_error'])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Listo: le vuelven a llegar los avisos');
        $this->assertSame(0, WhatsappBaja::count());
        $this->assertSame(1, $this->avisos($paquete));
        Http::assertNothingSent();
    }

    public function test_se_puede_quitar_sin_mandar_nada_y_se_busca_por_nombre_o_celular(): void
    {
        $paquete = $this->paquete(['destinatario_telefono' => '+59170000001', 'destinatario_nombre' => 'María Prueba']);
        $baja = $this->baja();
        $otra = $this->baja('59170000002');

        Livewire::test(ListWhatsappBajas::class)
            ->searchTable('María')->assertCanSeeTableRecords([$baja])->assertCanNotSeeTableRecords([$otra])
            ->searchTable('70000002')->assertCanSeeTableRecords([$otra])->assertCanNotSeeTableRecords([$baja])
            ->searchTable('')
            ->callTableAction('volver', $baja, data: ['motivo' => 'cualquiera'])
            ->assertHasTableActionErrors(['motivo'])
            ->setTableActionData(['motivo' => 'otro_paquete', 'enviar' => false])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();
        $this->assertSame(0, $this->avisos($paquete));
        $this->assertFalse(BajasWhatsapp::quitar($baja, 'por_error'));

        // De la ficha del cliente se llega a quitarlo
        $this->baja();
        $this->get('/admin/clientes/ficha?tel=59170000001')->assertOk()->assertSee('no-quieren-avisos?tableSearch=59170000001', false);
    }

    public function test_solo_administradores(): void
    {
        $baja = $this->baja();

        foreach (['cajero', 'repartidor'] as $rol) {
            $this->actingAs($this->usuario($rol));
            $this->assertFalse(WhatsappBajaResource::canViewAny());
            $this->get('/admin/no-quieren-avisos')->assertForbidden();
        }

        $this->expectException(HttpException::class);
        BajasWhatsapp::quitar($baja, 'por_error');
    }
}
