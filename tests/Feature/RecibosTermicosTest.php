<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Models\Impresion;
use App\Services\PagoRemitente;
use App\Services\TicketTermico;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Los recibos térmicos (20 de noviembre, a pedido de Franz, para ahorrar papel): sin QR (el del código lo tiene el
 * destinatario en el PDF de su aviso y el del vendedor va en el PDF del comprobante), y el comprobante de entrega solo
 * si el cliente lo pide. El del remitente, ese mismo día, de dos formas: con 1 a 3 paquetes, el detalle de cada uno
 * (unos 10 cm con uno: el corto de 8 cm quedó chico); con 4 o más, un renglón por paquete, para que un pedido de 10 no
 * salga largo.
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

    /** El renglón del ticket que tiene ese texto, sin los comandos de la impresora que lleva adentro (la negrita, el tamaño). */
    private function renglon(string $bytes, string $texto): string
    {
        $renglon = collect(explode("\n", $bytes))->first(fn (string $linea): bool => str_contains($linea, $texto));
        $this->assertNotNull($renglon, "Ningún renglón tiene «{$texto}»");

        // ESC @ (el que empieza el ticket) va solo; los demás llevan dos bytes más: ESC E 1, ESC a 1, GS ! n…
        return preg_replace('/\x1b@|[\x1b\x1d]../s', '', $renglon);
    }

    public function test_el_recibo_de_un_paquete_no_es_ni_largo_ni_chico_y_va_sin_qr(): void
    {
        $this->actingAs($ana = $this->usuario('cajero', ['name' => 'Ana Rojas']));
        $paquete = $this->paquete(['lote' => 'R-01005', 'registrado_por' => $ana->id, 'descripcion' => 'Caja de zapatos']);

        TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($paquete), conTalones: false);
        $bytes = $this->ticket();

        $this->assertSame('ENCARBOX', $this->renglon($bytes, 'ENCARBOX'));
        $this->assertStringContainsString('RECIBO R-01005', $bytes);
        $this->assertStringNotContainsString('paquetes', $bytes);
        // Cada uno con su celular a la derecha: el remitente revisa con este recibo que se anotaron bien
        $this->assertSame(str_pad('Remitente: Tienda de prueba', 35) . '+591 70000099', $this->renglon($bytes, 'Remitente:'));
        $this->assertSame(str_pad('Destinatario: Cliente de prueba', 35) . '+591 70000001', $this->renglon($bytes, 'Destinatario:'));
        $this->assertStringContainsString('Caja de zapatos (1 bulto)', $bytes);
        $this->assertStringContainsString('Bs 3.00, lo paga al retirar', $bytes);
        // El código de retiro, solo en su renglón y en letra grande
        $this->assertStringContainsString('CODIGO DE RETIRO', $bytes);
        $this->assertSame($paquete->codigo, $this->renglon($bytes, $paquete->codigo));
        $this->assertStringContainsString('Ana Rojas', $bytes);
        // Sin QR (el comando GS ( k), sin el lema y sin el bloque de la página del vendedor
        $this->assertStringNotContainsString("\x1d(k", $bytes);
        $this->assertStringNotContainsString('Custodia y entrega', $bytes);
        $this->assertStringNotContainsString('VEA COMO VAN', $bytes);
        // Unos 10 cm: el de 8 cm (15 renglones) quedó chico, y el de antes pasaba de 40
        $renglones = substr_count($bytes, "\n");
        $this->assertGreaterThanOrEqual(16, $renglones);
        $this->assertLessThanOrEqual(20, $renglones);
    }

    public function test_un_nombre_largo_no_se_corta(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete(['lote' => 'R-01006', 'destinatario_nombre' => 'Maria de los Angeles Gutierrez Mamani']);

        TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($paquete), conTalones: false);
        $bytes = $this->ticket();

        // El celular sube al renglón de la etiqueta y el nombre va entero abajo
        $this->assertSame(str_pad('Destinatario:', 35) . '+591 70000001', $this->renglon($bytes, 'Destinatario:'));
        $this->assertSame('Maria de los Angeles Gutierrez Mamani', $this->renglon($bytes, 'Maria'));
    }

    public function test_con_dos_o_tres_paquetes_cada_uno_lleva_su_detalle(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $juan = $this->paquete(['lote' => 'R-01007', 'destinatario_nombre' => 'Juan Rojas', 'destinatario_telefono' => '+59172222222', 'descripcion' => 'Ropa; Zapatos', 'bultos' => 2, 'costo_almacenaje' => 5]);
        $rosa = $this->paquete(['lote' => 'R-01007', 'destinatario_nombre' => 'Rosa Quispe', 'destinatario_telefono' => '+59173333333', 'descripcion' => 'Celular', 'fragil' => true]);

        TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($juan), conTalones: false);
        $bytes = $this->ticket();

        // «RECIBO R-01007 · 2 paquetes» (el punto va en la tabla de letras de la impresora)
        $this->assertMatchesRegularExpression('/RECIBO R-01007 . 2 paquetes/', $bytes);
        // Cada uno con su celular, qué es, su almacenaje y su código a la derecha
        $this->assertSame(str_pad('1) Juan Rojas', 35) . '+591 72222222', $this->renglon($bytes, 'Juan Rojas'));
        $this->assertSame('   Ropa; Zapatos (2 bultos)', $this->renglon($bytes, 'Ropa'));
        $this->assertSame(str_pad('   Almacenaje Bs 5.00', 38) . $juan->codigo, $this->renglon($bytes, $juan->codigo));
        $this->assertSame(str_pad('2) Rosa Quispe', 35) . '+591 73333333', $this->renglon($bytes, 'Rosa Quispe'));
        $this->assertSame('   Celular - FRAGIL', $this->renglon($bytes, 'FRAGIL'));
        $this->assertSame(str_pad('   Almacenaje Bs 3.00', 38) . $rosa->codigo, $this->renglon($bytes, $rosa->codigo));
        $this->assertStringContainsString('lo paga cada uno al', $bytes);
        // Sin el código grande ni QR: cada código va en su renglón
        $this->assertStringNotContainsString('CODIGO DE RETIRO', $bytes);
        $this->assertStringNotContainsString("\x1d(k", $bytes);
    }

    public function test_desde_cuatro_paquetes_va_un_renglon_por_paquete(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquetes = collect([
            ['Juan Rojas', 'Ropa; Zapatos', ['bultos' => 2]],
            ['Rosa Quispe', 'Celular', ['fragil' => true]],
            ['Carlos Mamani', 'Documentos', []],
            ['Pedro Arce', 'Libros', []],
            ['Maria de los Angeles Gutierrez Mamani', 'Repuestos de moto', []],
        ])->map(fn (array $datos, int $i) => $this->paquete(
            ['lote' => 'R-01008', 'destinatario_nombre' => $datos[0], 'destinatario_telefono' => '+5917100000' . $i, 'descripcion' => $datos[1]] + $datos[2],
        ));

        // El remitente pagó el almacenaje del primero y del cuarto
        PagoRemitente::cobrar($paquetes[0], 'efectivo');
        PagoRemitente::cobrar($paquetes[3], 'efectivo');

        TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($paquetes[0]), conTalones: false);
        $bytes = $this->ticket();

        $this->assertMatchesRegularExpression('/RECIBO R-01008 . 5 paquetes/', $bytes);
        // Un renglón por paquete: el número, el destinatario, qué es y su código a la derecha
        $this->assertSame(str_pad('1 Juan Rojas - Ropa; Zapatos', 38) . $paquetes[0]->codigo, $this->renglon($bytes, $paquetes[0]->codigo));
        $this->assertSame(str_pad('3 Carlos Mamani - Documentos', 38) . $paquetes[2]->codigo, $this->renglon($bytes, $paquetes[2]->codigo));
        // Lo que no entra se corta en una palabra: el código no se pierde
        $this->assertSame(str_pad('5 Maria de los Angeles Gutierrez', 38) . $paquetes[4]->codigo, $this->renglon($bytes, $paquetes[4]->codigo));
        // Los bultos y lo especial, en un segundo renglón: es la constancia de cómo lo dejó
        $this->assertSame('  2 bultos', $this->renglon($bytes, 'bultos'));
        $this->assertSame('  FRAGIL', $this->renglon($bytes, 'FRAGIL'));
        // Sin los celulares de los destinatarios (el del remitente, sí)
        $this->assertStringNotContainsString('+591 7100000', $bytes);
        $this->assertStringContainsString('+591 70000099', $bytes);
        // Lo pagado, con los números de esos paquetes
        $this->assertSame(str_pad('PAGADO ahora (efectivo)', 41) . 'Bs 6.00', $this->renglon($bytes, 'PAGADO ahora'));
        $this->assertSame('De los paquetes 1 y 4.', $this->renglon($bytes, 'De los paquetes'));
        $this->assertMatchesRegularExpression('/los dem.s lo pagan al/', $bytes);

        // Cada paquete más (sin nada especial), un renglón más
        $renglones = substr_count($bytes, "\n");
        $this->paquete(['lote' => 'R-01008', 'destinatario_nombre' => 'Luis Rocha', 'descripcion' => 'Mochila']);
        TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($paquetes[0]), conTalones: false);
        $this->assertSame($renglones + 1, substr_count($this->ticket(), "\n"));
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
