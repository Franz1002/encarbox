<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Models\Impresion;
use App\Models\Movimiento;
use App\Models\Package;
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

    public function test_desde_cuatro_paquetes_va_un_renglon_por_paquete_en_letra_chica(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquetes = collect([
            ['Juan Rodriguez Perez', 'Ropa; Zapatos', ['bultos' => 2, 'costo_almacenaje' => 5]],
            ['Rosa Quispe', 'Celular', ['fragil' => true]],
            ['Carlos Mamani', 'Documentos', []],
            ['Juan Daniel Colque Ledezma', 'Libros', []],
            ['Pedro Arce', 'Caja de cosmeticos y accesorios para el hogar', []],
        ])->map(fn (array $datos, int $i) => $this->paquete(
            ['lote' => 'R-01008', 'destinatario_nombre' => $datos[0], 'destinatario_telefono' => '+5917100000' . $i, 'descripcion' => $datos[1]] + $datos[2],
        ));
        $codigo = $paquetes->pluck('codigo');

        // El remitente pagó el almacenaje del primero y del cuarto
        PagoRemitente::cobrar($paquetes[0], 'efectivo');
        PagoRemitente::cobrar($paquetes[3], 'efectivo');

        TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($paquetes[0]), conTalones: false);
        $bytes = $this->ticket();

        $this->assertMatchesRegularExpression('/RECIBO R-01008 . 5 paquetes/', $bytes);

        // Un renglón de 64 letras por paquete, en letra chica (ESC M 1; después vuelve a la normal): el número, el primer
        // nombre y el primer apellido, el celular, qué es y el código a la derecha; si lo pagó el remitente, el monto antes
        $fila = fn (string $izq, string $der): string => str_pad($izq, 64 - strlen($der)) . $der;
        $this->assertStringContainsString("\x1bM\x01" . '1 Juan Rodriguez', $bytes);
        $this->assertStringContainsString("\x1bM\x00" . str_repeat('=', 48), $bytes);
        $this->assertSame($fila('1 Juan Rodriguez 71000000 Ropa; Zapatos', 'Bs 5.00 ' . $codigo[0]), $this->renglon($bytes, $codigo[0]));
        $this->assertSame($fila('2 Rosa Quispe    71000001 Celular - FRAGIL', $codigo[1]), $this->renglon($bytes, $codigo[1]));
        $this->assertSame($fila('3 Carlos Mamani  71000002 Documentos', $codigo[2]), $this->renglon($bytes, $codigo[2]));
        $this->assertSame($fila('4 Juan Colque    71000003 Libros', 'Bs 3.00 ' . $codigo[3]), $this->renglon($bytes, $codigo[3]));
        // Lo que no entra es qué es: se acorta en una palabra, sin la «y» suelta y con «...»
        $this->assertSame($fila('5 Pedro Arce     71000004 Caja de cosmeticos...', $codigo[4]), $this->renglon($bytes, $codigo[4]));
        // Cuántos bultos lo dice el «;» de la descripción
        $this->assertStringNotContainsString('bultos', $bytes);

        // Abajo, el total pagado (lo de cada paquete es el monto de su renglón) y quién paga el resto, en dos renglones
        $this->assertSame(str_pad('PAGADO ahora (efectivo)', 41) . 'Bs 8.00', $this->renglon($bytes, 'PAGADO ahora'));
        $this->assertStringNotContainsString('De los paquetes', $bytes);
        $this->assertStringContainsString('los que no tienen monto', $bytes);
        // («código» cuenta 6 letras, no los 7 bytes de antes: «celular.» entra en el mismo renglón)
        $this->assertMatchesRegularExpression('/^lo pagan al retirar, con su c.digo y su celular\.$/', $this->renglon($bytes, 'lo pagan al retirar'));

        // Cada paquete más (sin nada especial), un renglón más; un nombre largo va con la inicial
        $renglones = substr_count($bytes, "\n");
        $this->paquete(['lote' => 'R-01008', 'destinatario_nombre' => 'Maximiliano Villavicencio Rojas', 'descripcion' => 'Mochila']);
        TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($paquetes[0]), conTalones: false);
        $bytes = $this->ticket();
        $this->assertSame($renglones + 1, substr_count($bytes, "\n"));
        $this->assertStringStartsWith('6 M. Villavicencio 70000001 Mochila', $this->renglon($bytes, 'Villavicencio'));
    }

    public function test_los_recibos_de_prueba_salen_sin_guardar_ningun_paquete(): void
    {
        // En el hosting todo es de verdad: los de prueba no se guardan, no tocan la caja y sus códigos no abren nada
        $this->artisan('ticket:recibos-prueba')
            ->expectsOutputToContain('Los recibos de prueba (1 paquete, 3 paquetes, 10 paquetes) quedaron en espera.')
            ->assertSuccessful();

        $this->assertSame(0, Package::count());
        $this->assertSame(0, Movimiento::count());
        $this->assertSame(
            ['Recibo de prueba con 1 paquete', 'Recibo de prueba con 3 paquetes', 'Recibo de prueba con 10 paquetes'],
            Impresion::query()->orderBy('id')->pluck('descripcion')->all(),
        );

        // El de 3, con el detalle de cada uno; el de 10, en letra chica, con lo especial corto («GOLPEADO»)
        $tres = base64_decode(Impresion::query()->where('descripcion', 'Recibo de prueba con 3 paquetes')->value('datos'));
        $this->assertStringContainsString('Documentos - Caja golpeada', $tres);
        $diez = $this->ticket();
        $this->assertMatchesRegularExpression('/RECIBO PRUEBA . 10 paquetes/', $diez);
        $this->assertStringContainsString("\x1bM\x01", $diez);
        $this->assertStringContainsString('Documentos - GOLPEADO', $diez);
        $this->assertStringContainsString('ENB-PRUE10', $diez);

        // Uno solo, del tamaño que se pida y sin pagos; lo que no es un número de 1 a 30, no
        $this->artisan('ticket:recibos-prueba', ['cuantos' => ['4'], '--sin-pago' => true])->assertSuccessful();
        $this->assertSame('Recibo de prueba con 4 paquetes, sin pago', Impresion::query()->latest('id')->value('descripcion'));
        $this->assertStringNotContainsString('PAGADO', $this->ticket());

        $this->artisan('ticket:recibos-prueba', ['cuantos' => ['31']])->assertFailed();
        $this->assertSame(0, Package::count());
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

    /**
     * El talón va a la impresora con la conversión rápida (App\Support\ImagenTermica, 28 de noviembre: con 45 paquetes,
     * la de la biblioteca se llevaba casi todo el tiempo de registrar). Los puntos tienen que ser los mismos que daba
     * la biblioteca, byte por byte, con talones distintos: de uno y de varios bultos, frágil, con un nombre largo.
     */
    public function test_el_talon_sale_igual_con_la_conversion_rapida(): void
    {
        $paquetes = [
            $this->paquete(['destinatario_nombre' => 'María Fernández', 'ubicacion' => 'B4']),
            $this->paquete(['destinatario_nombre' => 'Juan Daniel Colque Ledezma de la Fuente', 'descripcion' => 'Camisa; Libro; Caja de zapatos', 'bultos' => 3, 'fragil' => true, 'ubicacion' => 'PISO']),
            $this->paquete(['destinatario_nombre' => 'Ña', 'ubicacion' => '']),
        ];
        $clase = new \ReflectionClass(TicketTermico::class);
        $ticket = $clase->newInstanceWithoutConstructor();
        $regular = (string) config('encarbox.fuente_regular');
        $negrita = (string) config('encarbox.fuente_negrita');

        foreach ($paquetes as $paquete) {
            foreach ([1, (int) $paquete->bultos] as $bulto) {
                $imagen = $clase->getMethod('dibujoTalon')->invoke($ticket, $paquete, $bulto, max(1, (int) $paquete->bultos), $regular, $negrita);
                $ruta = sys_get_temp_dir() . '/talon-prueba-' . uniqid() . '.png';
                imagepng($imagen, $ruta);

                $antes = \Mike42\Escpos\EscposImage::load($ruta, false);
                $ahora = new \App\Support\ImagenTermica($imagen);

                // Como Printer::bitImage: primero los puntos (la biblioteca lee la imagen recién ahí), después el tamaño
                $this->assertSame(md5($antes->toRasterFormat()), md5($ahora->toRasterFormat()), "El talón de {$paquete->destinatario_nombre} cambió");
                $this->assertSame($antes->getWidthBytes(), $ahora->getWidthBytes());
                $this->assertSame($antes->getHeight(), $ahora->getHeight());
                @unlink($ruta);
                // Y que no salga en blanco: el talón tiene texto y un QR
                $this->assertGreaterThan(1000, strlen(str_replace("\0", '', $ahora->toRasterFormat())));
            }
        }
    }
}
