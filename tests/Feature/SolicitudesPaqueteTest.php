<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Filament\Resources\PackageResource\Pages\ListPackages;
use App\Models\Bitacora;
use App\Models\Package;
use App\Models\SolicitudPaquete;
use App\Models\Sucursal;
use App\Models\Vendedor;
use App\Models\WhatsappMensaje;
use App\Notifications\AvisoPanel;
use App\Services\Avisos\AvisosPanel;
use App\Services\Avisos\AvisosVendedor;
use App\Services\DevolucionRemitente;
use App\Services\SolicitudesPaquete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Lo que la vendedora le pide a la oficina sobre un paquete (App\Services\SolicitudesPaquete, 22 de diciembre). Franz
 * eligió: Entregar avisa pero deja entregar (1A), y responden administradores y caja (2A). Nada cambia hasta que la oficina
 * responde.
 */
class SolicitudesPaqueteTest extends TestCase
{
    use RefreshDatabase;

    private Vendedor $vendedor;

    private Package $p;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-22 10:00:00');
        $this->vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->p = $this->suyo();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function suyo(array $columnas = []): Package
    {
        return $this->paquete(['remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '70000099', 'destinatario_nombre' => 'Ana Rojas', 'destinatario_telefono' => '+59170000001'], $columnas)->fresh();
    }

    private function pide(array $datos, ?Package $p = null, bool $ajax = true)
    {
        return $this->post("/v/{$this->vendedor->enlace}/paquete/" . ($p ?? $this->p)->codigo . '/pedir', $datos, $ajax ? ['X-Requested-With' => 'XMLHttpRequest'] : []);
    }

    /** Lo que dice la campana, sin repetir: cada persona tiene el suyo. */
    private function campana(): array
    {
        return DatabaseNotification::query()->where('type', AvisoPanel::class)->whereNull('read_at')->get()->map(fn ($n): string => $n->data['title'] . ' | ' . $n->data['body'])->unique()->values()->all();
    }

    public function test_pide_corregir_el_celular_y_no_cambia_hasta_que_la_oficina_lo_confirma(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true, 'services.whatsapp.token' => 'x', 'services.whatsapp.phone_number_id' => '1']);
        Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'a', 'messages' => [['id' => 'wamid.1']]])]);
        $caja = $this->usuario('cajero');

        $this->pide(['tipo' => 'celular', 'celular' => '7000 0002'])->assertOk()
            ->assertSee(['Listo, se lo pedimos a la oficina.', 'Nos pidió cambiar el celular a 70000002'])
            ->assertDontSee('<html', false);
        $this->assertSame('+59170000001', $this->p->fresh()->destinatario_telefono);
        $this->assertCount(1, $this->campana());
        $this->assertStringContainsString('Tienda Sol: un celular está mal | El de Ana R. (' . $this->p->codigo . ')', $this->campana()[0]);

        // Pedir lo mismo otra vez no llena la campana; con otro número, vale el nuevo
        $this->pide(['tipo' => 'celular', 'celular' => '70000002']);
        $this->pide(['tipo' => 'celular', 'celular' => '70000003']);
        $this->assertSame(['+59170000003'], SolicitudPaquete::query()->pluck('celular')->all());
        $this->assertCount(1, $this->campana());

        $this->actingAs($caja);
        Livewire::test(ListPackages::class)
            ->assertTableActionVisible('solicitud_celular', $this->p)
            ->assertTableActionHidden('solicitud_devolver', $this->p)
            ->assertSee('La vendedora dice que el celular está mal')
            ->mountTableAction('solicitud_celular', $this->p)
            ->assertSee(['Tenemos el 70000001 y dice que es el 70000003', 'llámala antes al 70000099'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified('Aviso enviado');

        $this->assertSame('+59170000003', $this->p->fresh()->destinatario_telefono);
        $this->assertSame('59170000003', WhatsappMensaje::query()->where('direccion', 'saliente')->sole()->telefono);
        $this->assertEqualsCanonicalizing(['Editó el paquete ' . $this->p->codigo, 'Aceptó lo que pidió la vendedora: ' . $this->p->codigo], Bitacora::query()->where('area', 'paquetes')->pluck('descripcion')->all());
        // Se apaga la campana, y ella lo ve
        AvisosPanel::apagarResueltos();
        $this->assertSame([], $this->campana());
        $this->get("/v/{$this->vendedor->enlace}/paquete/{$this->p->codigo}")->assertSee('Corregimos el celular de su cliente.');
        Livewire::test(ListPackages::class)->assertTableActionHidden('solicitud_celular', $this->p->fresh());
    }

    public function test_lo_mal_pedido_no_se_guarda(): void
    {
        $this->pide(['tipo' => 'celular', 'celular' => '123'])->assertOk()->assertSee('El celular no es válido')->assertSee('value="123"', false);
        $this->pide(['tipo' => 'celular', 'celular' => '70000001'])->assertSee('Ese es el celular que ya tenemos anotado.');
        $this->pide(['tipo' => 'otra', 'nota' => 'x'])->assertSee('Este paquete ya no se puede devolver desde aquí');
        $this->pide(['cancelar' => 'celular'])->assertSee('Ya no se puede cancelar');

        $entregado = $this->suyo(['estado' => 'entregado', 'fecha_entrega' => now()]);
        $this->pide(['tipo' => 'celular', 'celular' => '70000002'], $entregado)->assertSee('Este paquete ya no espera');
        $this->get("/v/{$this->vendedor->enlace}/paquete/{$entregado->codigo}")->assertDontSee(['El celular está mal', 'Quiero que me lo devuelvan']);
        // Lo que va a domicilio ya lo pagó su cliente
        $domicilio = $this->suyo(['domicilio' => true, 'domicilio_estado' => 'programado', 'domicilio_pagado_at' => now()]);
        $this->pide(['tipo' => 'devolver'], $domicilio)->assertSee('ya no se puede devolver desde aquí');

        // Uno de otra vendedora, o con un enlace que no existe
        $this->pide(['tipo' => 'devolver'], $this->paquete(['remitente_telefono' => '70000098']))->assertNotFound();
        $this->post('/v/' . str_repeat('a', 20) . "/paquete/{$this->p->codigo}/pedir", ['tipo' => 'devolver'])->assertNotFound();
        $this->assertSame(0, SolicitudPaquete::count());
        $this->assertSame([], $this->campana());
    }

    public function test_pide_que_se_lo_devuelvan_y_entregar_avisa_pero_deja(): void
    {
        $caja = $this->usuario('cajero');
        // Sin JavaScript vuelve a la página del paquete
        $this->pide(['tipo' => 'devolver', 'nota' => 'Mi cliente canceló'], ajax: false)->assertRedirect("/v/{$this->vendedor->enlace}/paquete/{$this->p->codigo}");
        $this->get("/v/{$this->vendedor->enlace}/paquete/{$this->p->codigo}")->assertSee(['Listo, se lo pedimos a la oficina.', 'Nos pidió que se lo devolvamos']);

        $this->actingAs($caja);
        Livewire::test(ListPackages::class)
            ->mountTableAction('solicitud_devolver', $this->p)
            ->assertSee('«Mi cliente canceló»')
            ->setTableActionData(['decision' => 'si', 'respuesta' => 'Desde mañana a las 9'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified('Le avisamos que puede pasar');
        $this->assertSame('pendiente', $this->p->fresh()->estado);
        $this->get("/v/{$this->vendedor->enlace}/paquete/{$this->p->codigo}")->assertSee(['Se lo guardamos: puede pasar a recogerlo', 'Desde mañana a las 9', 'Ya no quiero que me lo devuelvan']);

        // 1A: avisa, y se puede entregar
        Livewire::test(EntregaPaquete::class)->set('busqueda', $this->p->codigo)->call('buscar')
            ->assertSee(['La vendedora pidió que se lo devuelvan', 'al 70000099'])
            ->set('telefonoVerificacion', '70000001')->set('metodoCobro', 'efectivo')->set('cobroConfirmado', true)->call('confirmarEntrega');
        $this->assertSame('entregado', $this->p->fresh()->estado);
        $this->get("/v/{$this->vendedor->enlace}/paquete/{$this->p->codigo}")->assertDontSee('Se lo guardamos');

        // Otro que sí se devuelve, con el botón de siempre
        $otro = $this->suyo();
        SolicitudesPaquete::pedir($this->vendedor, $otro, 'devolver');
        $this->assertTrue(SolicitudesPaquete::pideDevolucion($otro->fresh()));
        DevolucionRemitente::devolver($otro, $caja, 'Canceló');
        $this->assertFalse(SolicitudesPaquete::pideDevolucion($otro->fresh()));
        AvisosPanel::apagarResueltos();
        $this->assertSame([], $this->campana());
    }

    public function test_decir_que_no_pide_un_motivo_y_ella_lo_ve_y_puede_pedir_de_nuevo(): void
    {
        SolicitudesPaquete::pedir($this->vendedor, $this->p, 'devolver');
        $this->actingAs($this->usuario('admin'));

        Livewire::test(ListPackages::class)
            ->callTableAction('solicitud_devolver', $this->p, data: ['decision' => 'no', 'respuesta' => ''])
            ->assertHasTableActionErrors(['respuesta' => 'required'])
            ->setTableActionData(['decision' => 'no', 'respuesta' => 'Su cliente ya pagó'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();
        $this->get("/v/{$this->vendedor->enlace}/paquete/{$this->p->codigo}")->assertSee(['No podemos devolvérselo.', 'Su cliente ya pagó', 'Quiero que me lo devuelvan']);

        // A la semana ya no lo ve
        Carbon::setTestNow(now()->addDays(8));
        $this->get("/v/{$this->vendedor->enlace}/paquete/{$this->p->codigo}")->assertDontSee('Su cliente ya pagó');
    }

    public function test_cancelarlo_lo_quita_de_la_campana_y_ya_no_se_puede_responder(): void
    {
        $caja = $this->usuario('cajero');
        $solicitud = SolicitudesPaquete::pedir($this->vendedor, $this->p, 'celular', '70000002');
        $this->assertCount(1, $this->campana());

        $this->pide(['cancelar' => 'celular'])->assertSee(['Listo, lo cancelamos.', 'El celular está mal']);
        $this->assertSame([], $this->campana());
        $this->assertFalse(SolicitudesPaquete::responder($solicitud, $caja, true));
        $this->assertSame('+59170000001', $this->p->fresh()->destinatario_telefono);

        // Si alguien lo corrige con «Editar», tampoco queda nada por responder
        $otra = SolicitudesPaquete::pedir($this->vendedor, $this->p->fresh(), 'celular', '70000002');
        $this->p->update(['destinatario_telefono' => '+59170000002']);
        $this->assertNull(SolicitudesPaquete::abierta($this->p->fresh(), 'celular'));
        $this->assertFalse(SolicitudesPaquete::responder($otra, $caja, true));
    }

    public function test_responden_administradores_y_caja_de_su_sucursal(): void
    {
        $quillacollo = Sucursal::query()->where('nombre', 'Quillacollo')->sole();
        $quillacollo->forceFill(['activa' => true])->save();
        $general = $this->usuario('admin');
        $deAqui = $this->usuario('cajero', ['sucursal_id' => $this->p->sucursal_id]);
        $deAlla = $this->usuario('cajero', ['sucursal_id' => $quillacollo->id]);
        $repartidor = $this->usuario('repartidor');

        $solicitud = SolicitudesPaquete::pedir($this->vendedor, $this->p, 'devolver');
        $avisados = DatabaseNotification::query()->pluck('notifiable_id')->map(fn ($id): int => (int) $id);
        $this->assertEqualsCanonicalizing([$general->id, $deAqui->id], $avisados->intersect([$general->id, $deAqui->id, $deAlla->id, $repartidor->id])->values()->all());

        $this->expectException(HttpException::class);
        SolicitudesPaquete::responder($solicitud, $repartidor, true);
    }

    public function test_el_filtro_y_el_aviso_en_su_celular(): void
    {
        $otro = $this->suyo();
        $solicitud = SolicitudesPaquete::pedir($this->vendedor, $this->p, 'celular', '70000002');
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);
        Livewire::test(ListPackages::class)->filterTable('pide_vendedora')->assertCanSeeTableRecords([$this->p])->assertCanNotSeeTableRecords([$otro]);

        $this->assertNull(AvisosVendedor::mensaje('respuesta', $this->vendedor, $solicitud->id));
        SolicitudesPaquete::responder($solicitud, $caja, true);
        $aviso = AvisosVendedor::mensaje('respuesta', $this->vendedor, $solicitud->id)['datos'];
        $this->assertSame(['Corregimos el celular', "El de Ana R. ({$this->p->codigo})."], [$aviso['titulo'], $aviso['cuerpo']]);
        $this->assertStringNotContainsString('70000002', json_encode($aviso));
        Livewire::test(ListPackages::class)->filterTable('pide_vendedora')->assertCanNotSeeTableRecords([$this->p, $otro]);
    }
}
