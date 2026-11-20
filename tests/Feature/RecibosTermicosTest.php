<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Models\Impresion;
use App\Services\TicketTermico;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Los recibos térmicos cortos (20 de noviembre, a pedido de Franz, para ahorrar papel): un dato por línea y sin QR (el
 * del código lo tiene el destinatario en el PDF de su aviso y el del vendedor va en el PDF del comprobante), y el
 * comprobante de entrega solo si el cliente lo pide.
 */
class RecibosTermicosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 10:15:00');
        // En espera, como en el hosting: así se ve lo que saldría por la impresora
        config(['encarbox.impresion' => 'cola', 'encarbox.imprimir_al_registrar' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Los bytes del último ticket (los acentos van en la tabla de letras de la impresora: se mira lo que no los lleva). */
    private function ticket(): string
    {
        return base64_decode(Impresion::query()->latest('id')->firstOrFail()->datos);
    }

    public function test_el_recibo_de_un_paquete_es_corto_y_sin_qr(): void
    {
        $this->actingAs($ana = $this->usuario('cajero', ['name' => 'Ana Rojas']));
        $paquete = $this->paquete(['lote' => 'R-01005', 'registrado_por' => $ana->id]);

        TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($paquete), conTalones: false);
        $bytes = $this->ticket();

        $this->assertStringContainsString('RECIBO R-01005', $bytes);
        $this->assertStringContainsString('Para: Cliente de prueba', $bytes);
        $this->assertStringContainsString('CODIGO DE RETIRO', $bytes);
        $this->assertStringContainsString($paquete->codigo, $bytes);
        $this->assertStringContainsString('Ana Rojas', $bytes);
        // Sin QR (el comando GS ( k), sin el lema y sin el bloque de la página del vendedor
        $this->assertStringNotContainsString("\x1d(k", $bytes);
        $this->assertStringNotContainsString('Custodia y entrega', $bytes);
        $this->assertStringNotContainsString('VEA COMO VAN', $bytes);
        // Unas 15 líneas: antes eran más de 40
        $this->assertLessThanOrEqual(18, substr_count($bytes, "\n"));
    }

    public function test_el_recibo_de_varios_lleva_el_codigo_de_cada_uno(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $juan = $this->paquete(['lote' => 'R-01006', 'destinatario_nombre' => 'Juan Rojas', 'descripcion' => 'Ropa; Zapatos', 'bultos' => 2]);
        $rosa = $this->paquete(['lote' => 'R-01006', 'destinatario_nombre' => 'Rosa Quispe', 'descripcion' => 'Celular', 'fragil' => true]);

        TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($juan), conTalones: false);
        $bytes = $this->ticket();

        $this->assertStringContainsString('RECIBO R-01006 (2 paquetes)', $bytes);
        $this->assertStringContainsString('1) Juan Rojas', $bytes);
        $this->assertStringContainsString('Ropa; Zapatos (2 bultos)', $bytes);
        $this->assertStringContainsString('2) Rosa Quispe', $bytes);
        $this->assertStringContainsString('Celular - FRAGIL', $bytes);
        $this->assertStringContainsString($juan->codigo, $bytes);
        $this->assertStringContainsString($rosa->codigo, $bytes);
        $this->assertStringNotContainsString("\x1d(k", $bytes);
    }

    public function test_al_entregar_no_se_imprime_nada_y_el_comprobante_sale_si_lo_piden(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete();

        $pagina = Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->set('telefonoVerificacion', '70000001')
            ->set('cobroConfirmado', true)
            ->call('confirmarEntrega');

        $this->assertSame('entregado', $paquete->fresh()->estado);
        $this->assertSame(0, Impresion::count());

        // El cliente lo pide: «Imprimir comprobante» en el aviso de entregado (la pantalla ya se limpió). Sale corto
        $pagina->assertNotified('Paquete entregado correctamente')
            ->dispatch('imprimir-comprobante', paquete: $paquete->id);

        $bytes = $this->ticket();
        $this->assertStringContainsString('ENTREGA ' . $paquete->codigo, $bytes);
        $this->assertStringContainsString('TOTAL COBRADO (efectivo)', $bytes);
        $this->assertLessThanOrEqual(10, substr_count($bytes, "\n"));

        // O buscándolo otra vez, en su resumen (el primero ya salió: si siguiera esperando, la cola lo reemplazaría)
        Impresion::query()->update(['estado' => Impresion::IMPRESA, 'impresa_at' => now()]);

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->assertSee('Imprimir comprobante')
            ->call('reimprimirComprobante');

        $this->assertSame(2, Impresion::count());
    }

    public function test_el_repartidor_no_imprime_comprobantes(): void
    {
        $this->actingAs($this->usuario('repartidor'));
        $paquete = $this->paquete([], ['estado' => 'entregado', 'recargo_cobrado' => 3, 'fecha_entrega' => now()]);

        Livewire::test(EntregaPaquete::class)->dispatch('imprimir-comprobante', paquete: $paquete->id);

        $this->assertSame(0, Impresion::count());
    }
}
