<?php

namespace Tests\Feature;

use App\Console\Commands\ImpresionAtender;
use App\Filament\Pages\Impresora;
use App\Services\Contingencia;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * La lista para trabajar sin internet (4 de diciembre): la PC de la oficina la baja cada 5 minutos y la guarda como una
 * página que se abre sin internet, para seguir entregando si se cae la conexión o el sistema.
 */
class ContingenciaTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'clave-de-prueba-de-la-oficina';

    protected function setUp(): void
    {
        parent::setUp();

        config(['encarbox.impresion' => 'cola', 'encarbox.impresion_token' => self::CLAVE]);
        Carbon::setTestNow('2026-12-10 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pedir(?string $clave = self::CLAVE)
    {
        return $this->postJson('/api/impresion/contingencia', [], $clave ? ['Authorization' => 'Bearer ' . $clave] : []);
    }

    public function test_solo_la_pc_de_la_oficina_con_la_clave(): void
    {
        $this->pedir(null)->assertForbidden();
        $this->pedir('otra-clave')->assertForbidden();
        $this->pedir()->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        // Sin la impresión en espera, la dirección no existe
        config(['encarbox.impresion' => 'directa']);
        $this->pedir()->assertNotFound();
    }

    public function test_trae_solo_lo_que_espera_con_lo_que_hay_que_cobrar_cada_dia(): void
    {
        // Registrado el 4 de diciembre: el 10 lleva 6 días (1 período) y el 11, 7 días (sigue en 1); el 12, 2 períodos
        Carbon::setTestNow('2026-12-04 15:00');
        $espera = $this->paquete(['destinatario_nombre' => 'María Fernández', 'destinatario_telefono' => '+59170012345', 'ubicacion' => 'B4', 'costo_almacenaje' => 3]);
        $entregado = $this->paquete(['destinatario_nombre' => 'Juan Pérez'], ['estado' => 'entregado']);
        Carbon::setTestNow('2026-12-10 10:00');

        $lista = $this->pedir()->assertOk()->json();

        $this->assertSame(['2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14', '2026-12-15', '2026-12-16'], $lista['dias']);
        $this->assertCount(1, $lista['paquetes']);

        $p = $lista['paquetes'][0];
        $this->assertSame($espera->id, $p['talon']);
        $this->assertSame($espera->codigo, $p['codigo']);
        $this->assertSame('María Fernández', $p['nombre']);
        $this->assertSame('70012345', $p['celular']);
        $this->assertSame('B4', $p['casillero']);
        $this->assertEquals(3, $p['cobrar']['2026-12-10']);
        $this->assertEquals(3, $p['cobrar']['2026-12-11']);
        $this->assertEquals(6, $p['cobrar']['2026-12-12']);
        $this->assertStringNotContainsString($entregado->codigo, json_encode($lista));
    }

    public function test_descuenta_lo_ya_pagado_y_avisa_el_domicilio_pagado(): void
    {
        $this->paquete(['destinatario_nombre' => 'Ana Rojas'], [
            'almacenaje_pagado' => 3,
            'domicilio' => true,
            'domicilio_estado' => 'programado',
            'domicilio_monto' => 15,
            'domicilio_pagado_at' => now(),
        ]);

        $p = Contingencia::lista()['paquetes'][0];

        $this->assertEquals(0, $p['cobrar']['2026-12-10']);
        $this->assertStringContainsString('domicilio pagado', implode(' ', $p['notas']));
    }

    public function test_la_pagina_lleva_los_datos_sin_nada_de_afuera_y_sin_html_del_cliente(): void
    {
        $this->paquete(['destinatario_nombre' => '<script>alert(1)</script> Pérez']);

        $html = Contingencia::pagina(Contingencia::lista());

        $this->assertStringContainsString('Encarbox sin internet', $html);
        $this->assertStringContainsString('Imprimir hoja para anotar', $html);
        $this->assertStringContainsString('Qué hacer si se cae internet o el sistema', $html);
        // Se abre sin internet: nada que pida otra dirección
        $this->assertDoesNotMatchRegularExpression('#<(script|link|img)[^>]+(src|href)=#i', $html);
        // Lo que escribió alguien va como dato, nunca como etiqueta
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }

    public function test_la_ventana_de_la_oficina_la_guarda_y_la_pagina_impresora_lo_dice(): void
    {
        Storage::fake('local');
        $this->paquete(['destinatario_nombre' => 'María Fernández']);
        $lista = Contingencia::lista();

        config(['encarbox.impresion_url' => 'https://encarbox.test']);
        Http::fake(['encarbox.test/api/impresion/contingencia' => Http::response($lista)]);

        $this->bajarLista();

        $guardada = Storage::disk('local')->get(Contingencia::ARCHIVO);
        $this->assertStringContainsString('María Fernández', $guardada);
        Http::assertSent(fn ($pedido) => $pedido->hasHeader('Authorization', 'Bearer ' . self::CLAVE));

        // El servidor anota cuándo la bajó, y la página «Impresora» lo dice
        $this->pedir()->assertOk();
        $this->actingAs($this->usuario('admin'));
        Livewire::test(Impresora::class)->assertSee('Lista para trabajar sin internet: la guardó la PC de la oficina hoy a las 10:00');
    }

    public function test_si_no_la_puede_bajar_queda_la_de_antes(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put(Contingencia::ARCHIVO, 'la de antes');

        config(['encarbox.impresion_url' => 'https://encarbox.test']);
        Http::fake(['encarbox.test/*' => Http::response('error', 500)]);

        $salida = $this->bajarLista();

        $this->assertSame('la de antes', Storage::disk('local')->get(Contingencia::ARCHIVO));
        $this->assertStringContainsString('Queda la de antes', $salida);
    }

    /** Lo que hace la ventana de la oficina cada 5 minutos, sin su vuelta de siempre (que no termina). */
    private function bajarLista(): string
    {
        $comando = $this->app->make(ImpresionAtender::class);
        $comando->setLaravel($this->app);
        $buffer = new BufferedOutput();
        $comando->setOutput(new OutputStyle(new ArrayInput([]), $buffer));

        $url = new \ReflectionProperty($comando, 'url');
        $url->setValue($comando, 'https://encarbox.test');

        (new \ReflectionMethod($comando, 'bajarLista'))->invoke($comando);

        return $buffer->fetch();
    }
}
