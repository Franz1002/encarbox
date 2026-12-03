<?php

namespace Tests\Feature;

use App\Filament\Pages\CostosWhatsapp as PantallaCostos;
use App\Models\Package;
use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\CostosWhatsapp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Costos de WhatsApp por día (28 de noviembre, a pedido de Franz: «registré 45, ¿cuánto me costó?»): el total del
 * día, qué se pagó por tipo, por recibo, lo gratis y por qué, lo que no llegó y lo que dice Meta de ese día.
 */
class CostosWhatsappDiaTest extends TestCase
{
    use RefreshDatabase;

    private int $wamid = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-28 18:40:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function mensaje(?Package $paquete, array $datos, string $cuando = '2026-11-28 10:00:00'): WhatsappMensaje
    {
        $m = WhatsappMensaje::create($datos + [
            'package_id' => $paquete?->id,
            'direccion' => 'saliente',
            'telefono' => '59170000001',
            'wamid' => 'wamid.prueba.' . (++$this->wamid),
        ]);
        $m->forceFill(['created_at' => $cuando, 'updated_at' => $cuando])->save();

        return $m;
    }

    private function aviso(Package $paquete, string $estado, ?bool $cobrado, array $mas = []): WhatsappMensaje
    {
        return $this->mensaje($paquete, $mas + ['tipo' => 'template', 'plantilla' => 'aviso_paquete_con_pdf', 'estado' => $estado, 'cobrado' => $cobrado, 'categoria' => 'utility']);
    }

    /** Un día como el del 28: un recibo de 3 de Tienda Sol con su comprobante y uno de 2 de María López. */
    private function unDia(): array
    {
        $this->actingAs($this->usuario('admin'));
        $sol = collect(range(1, 3))->map(fn () => $this->paquete(['lote' => 'R-01023', 'remitente_nombre' => 'Tienda Sol']));
        $maria = collect(range(1, 2))->map(fn () => $this->paquete(['lote' => 'R-01024', 'remitente_nombre' => 'María López']));

        $this->aviso($sol[0], 'read', true);
        $this->aviso($sol[1], 'delivered', true);
        // El cliente había escrito antes: Meta no la cobró
        $this->aviso($sol[2], 'read', false);
        // El comprobante del recibo va en su primer paquete; Meta todavía no avisó si se cobra: se cuenta como pagado
        $this->mensaje($sol[0], ['tipo' => 'template', 'plantilla' => 'comprobante_remitente', 'estado' => 'delivered', 'cobrado' => null]);
        $this->aviso($maria[0], 'failed', null, ['error' => '(#131026) Message undeliverable: not a valid WhatsApp user']);
        $this->aviso($maria[1], 'sent', null);

        // Las respuestas dentro de las 24 horas y lo que llegó: gratis
        $this->mensaje($sol[0], ['tipo' => 'text', 'contenido' => 'Su cobro…', 'estado' => 'read']);
        $this->mensaje(null, ['tipo' => 'image', 'estado' => 'delivered']);
        foreach (range(1, 3) as $i) {
            $this->mensaje(null, ['direccion' => 'entrante', 'tipo' => 'text', 'contenido' => 'Hola', 'estado' => 'recibido']);
        }

        // El día anterior, no cuenta
        $this->aviso($sol[0], 'read', true, ['wamid' => 'wamid.ayer'])->forceFill(['created_at' => '2026-11-27 12:00:00'])->save();

        return [$sol, $maria];
    }

    public function test_el_detalle_del_dia_por_tipo_por_recibo_gratis_y_lo_que_no_llego(): void
    {
        [, $maria] = $this->unDia();

        $d = CostosWhatsapp::delDia(today());

        $this->assertSame(3, $d['pagadas']);
        $this->assertSame(0.0339, $d['usd']);
        $this->assertSame(0.24, $d['bs']);
        $this->assertSame(6, $d['gratis']);
        $this->assertSame(1, $d['en_camino']);
        $this->assertSame(1, $d['fallidas']);

        $this->assertSame(['Avisos de paquete', 'Comprobantes al remitente'], array_column($d['por_tipo'], 'nombre'));
        $this->assertSame([2, 1], array_column($d['por_tipo'], 'cantidad'));

        [$sol, $deMaria] = $d['por_recibo'];
        $this->assertSame(['R-01023', 'Tienda Sol', 3, 2, 1, 'pagado'], [$sol['lote'], $sol['remitente'], $sol['paquetes'], $sol['avisos_pagados'], $sol['avisos_gratis'], $sol['comprobante']]);
        $this->assertSame(0.24, $sol['bs']);
        $this->assertSame(['R-01024', 0, 1, 1], [$deMaria['lote'], $deMaria['avisos_pagados'], $deMaria['fallidos'], $deMaria['en_camino']]);

        $this->assertSame([1, 2, 3], array_column($d['gratis_detalle'], 'cantidad'));
        $this->assertSame($maria[0]->codigo, $d['fallidos'][0]['codigo']);
        $this->assertStringContainsString('no tiene WhatsApp', $d['fallidos'][0]['motivo']);

        // Sin el envío por WhatsApp encendido no se le pregunta a Meta
        $this->assertNull($d['meta']);

        // Otro día: el de antes tiene solo su aviso
        $this->assertSame(1, CostosWhatsapp::delDia(Carbon::parse('2026-11-27'))['pagadas']);
    }

    public function test_lo_que_dice_meta_de_ese_dia(): void
    {
        $this->unDia();
        config([
            'encarbox.whatsapp_api_enabled' => true,
            'services.whatsapp.token' => 'token-de-prueba',
            'services.whatsapp.phone_number_id' => '100000000000001',
            'services.whatsapp.waba_id' => '300000000000003',
        ]);
        Http::fake(['graph.facebook.com/*' => Http::response(['pricing_analytics' => ['data' => [['data_points' => [
            ['start' => 1764288000, 'end' => 1764374400, 'pricing_type' => 'REGULAR', 'pricing_category' => 'UTILITY', 'volume' => 3, 'cost' => 0.039],
            ['start' => 1764288000, 'end' => 1764374400, 'pricing_type' => 'FREE_CUSTOMER_SERVICE', 'pricing_category' => 'UTILITY', 'volume' => 1, 'cost' => 0],
        ]]]]])]);

        $meta = CostosWhatsapp::delDia(today())['meta'];

        $this->assertSame(3, $meta['pagadas']);
        $this->assertSame(0.039, $meta['usd']);
        // Meta cuenta el día por la hora universal: en Bolivia, de las 20:00 del 27 a las 20:00 del 28
        $this->assertSame(3, $meta['sistema']);
        $this->assertSame('2026-11-27 20:00', $meta['desde']->format('Y-m-d H:i'));
        $this->assertSame('2026-11-28 20:00', $meta['hasta']->format('Y-m-d H:i'));
    }

    public function test_la_pantalla_muestra_el_dia_y_se_elige_otro(): void
    {
        $this->unDia();

        Livewire::test(PantallaCostos::class)
            ->assertSet('dia', '2026-11-28')
            ->assertSee('Hoy, sábado 28 de noviembre')
            ->assertSee('Qué se pagó')
            ->assertSee('Avisos de paquete')
            ->assertSee('R-01023 · Tienda Sol')
            ->assertSee('Gratis (no se cobran)')
            ->assertSee('No llegó (no se cobra)')
            ->assertSee('1 en camino')
            // Una barra del gráfico, y las flechas (nunca después de hoy)
            ->call('verDia', 27)
            ->assertSet('dia', '2026-11-27')
            ->assertSee('Viernes 27 de noviembre')
            ->call('moverDia', 1)
            ->assertSet('dia', '2026-11-28')
            ->call('moverDia', 1)
            ->assertSet('dia', '2026-11-28')
            ->call('verDia', 30)
            ->assertSet('dia', '2026-11-28')
            // El mes anterior: el último día de octubre, y la flecha vuelve a noviembre
            ->call('verMes', 'anterior')
            ->assertSet('dia', '2026-10-31')
            ->assertSee('Ese día no salió ni llegó ningún mensaje.')
            ->call('moverDia', 1)
            ->assertSet('dia', '2026-11-01')
            ->assertSet('mes', 'actual');
    }

    public function test_caja_lo_ve_y_el_repartidor_no(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $this->get(PantallaCostos::getUrl())->assertOk()->assertSee('Hoy, sábado 28 de noviembre', false);

        $this->actingAs($this->usuario('repartidor'));
        $this->get(PantallaCostos::getUrl())->assertForbidden();
    }
}
