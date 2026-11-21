<?php

namespace Tests\Feature;

use App\Filament\Pages\MapaDomicilios;
use App\Filament\Pages\MiRuta;
use App\Models\Package;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Mi ruta: "Salir a ruta" y los enlaces que salen del sistema (21 de noviembre).
 *
 * - "Salir a ruta" pasa a "En ruta" los domicilios pagados de quien la toca, los de hoy y los atrasados. Un segundo toque
 *   (o la misma cuenta en otra pantalla) no vuelve a salir ni avisa "Saliste a ruta con 0 paquetes".
 * - "Cómo llegar", "WhatsApp" y "Abrir la ruta en Google Maps" abren en otra pestaña: en la computadora reemplazaban el
 *   panel, porque el botón de Filament pierde su target="_blank" cuando el enlace lo pone Alpine.
 */
class MiRutaTest extends TestCase
{
    use RefreshDatabase;

    private User $luis;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-21 09:00:00');
        $this->luis = $this->usuario('repartidor', ['name' => 'Luis']);
        $this->actingAs($this->luis);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un domicilio de $repartidor para ese día (null: sin día), pagado salvo que el estado diga otra cosa. */
    private function domicilio(User $repartidor, ?string $dia, string $estado = 'programado'): Package
    {
        return $this->paquete([], [
            'domicilio' => true,
            'domicilio_estado' => $estado,
            'domicilio_pagado_at' => $estado === 'programado' ? now() : null,
            'domicilio_fecha' => $dia,
            'domicilio_repartidor_id' => $repartidor->id,
            'domicilio_lat' => -17.39,
            'domicilio_lng' => -66.16,
        ]);
    }

    /** Los títulos de los avisos que salieron desde la última vez que se miró. */
    private function avisos(): array
    {
        return collect(session()->pull('filament.notifications', []))->pluck('title')->all();
    }

    public function test_salir_a_ruta_saca_mis_paquetes_pagados_de_hoy_y_los_atrasados(): void
    {
        $hoy = $this->domicilio($this->luis, '2026-11-21');
        $atrasado = $this->domicilio($this->luis, '2026-11-20');
        $sinDia = $this->domicilio($this->luis, null);
        $manana = $this->domicilio($this->luis, '2026-11-23');
        $deOtro = $this->domicilio($this->usuario('repartidor', ['name' => 'Ana']), '2026-11-21');
        $sinPagar = $this->domicilio($this->luis, '2026-11-21', 'esperando_pago');

        Livewire::test(MiRuta::class)->call('salirARuta')->assertReturned(3);

        $this->assertSame(['Saliste a ruta con 3 paquetes'], $this->avisos());

        foreach ([$hoy, $atrasado, $sinDia] as $paquete) {
            $paquete->refresh();
            $this->assertSame('en_ruta', $paquete->domicilio_estado);
            // La hora de salida la ve el cliente en el seguimiento de la web
            $this->assertSame('2026-11-21 09:00:00', (string) $paquete->domicilio_en_ruta_at);
        }

        foreach ([$manana, $deOtro] as $paquete) {
            $paquete->refresh();
            $this->assertSame('programado', $paquete->domicilio_estado);
            $this->assertNull($paquete->domicilio_en_ruta_at);
        }

        $this->assertSame('esperando_pago', $sinPagar->fresh()->domicilio_estado);
    }

    public function test_un_segundo_toque_en_salir_a_ruta_no_avisa_con_cero_paquetes(): void
    {
        $paquete = $this->domicilio($this->luis, '2026-11-21');

        Livewire::test(MiRuta::class)->call('salirARuta')->assertReturned(1);
        $this->assertSame(['Saliste a ruta con 1 paquete'], $this->avisos());

        // El segundo toque (o la misma cuenta en otra pantalla), un rato después
        Carbon::setTestNow('2026-11-21 09:05:00');

        Livewire::test(MiRuta::class)->call('salirARuta')->assertReturned(0);

        // Dice lo que pasó, y no "Saliste a ruta con 0 paquetes"
        $aviso = collect(session()->pull('filament.notifications', []))->sole();
        $this->assertSame('No había paquetes por salir', $aviso['title']);
        $this->assertSame('Los tuyos ya están en ruta, o tu lista cambió.', $aviso['body']);
        $this->assertSame('warning', $aviso['status']);

        // El paquete sigue en ruta con la hora de la primera salida
        $paquete->refresh();
        $this->assertSame('en_ruta', $paquete->domicilio_estado);
        $this->assertSame('2026-11-21 09:00:00', (string) $paquete->domicilio_en_ruta_at);

        // Y la página no vuelve a pedir la salida mientras espera la respuesta de la primera: el segundo toque llega
        // antes de que el botón se apague
        $guion = File::get(public_path('js/mi-ruta.js'));
        $this->assertMatchesRegularExpression('/async salir\(\) \{\s*(?:\/\/[^\n]*\s*)*if \(this\.saliendo\) return;\s*this\.saliendo = true;/', $guion);
    }

    public function test_sin_nada_por_salir_no_dice_que_salio(): void
    {
        // Sus paquetes pasaron a otro repartidor con la pantalla abierta: el botón todavía decía "Salir a ruta (1)"
        $this->domicilio($this->usuario('repartidor', ['name' => 'Ana']), '2026-11-21');

        Livewire::test(MiRuta::class)->call('salirARuta')->assertReturned(0);

        $this->assertSame(['No había paquetes por salir'], $this->avisos());
    }

    public function test_los_enlaces_que_salen_del_sistema_abren_en_otra_pestana(): void
    {
        // En Mi ruta: "Cómo llegar" y "WhatsApp" de la parada, "Abrir la ruta en Google Maps" y la lista para firmar
        $miRuta = $this->enlaces(Livewire::test(MiRuta::class)->html());

        foreach (['actual.llegar', 'actual.whatsapp', 't.url', 'urlLista'] as $enlace) {
            $this->assertArrayHasKey($enlace, $miRuta, "Mi ruta ya no tiene el enlace {$enlace}");
            $this->assertStringContainsString('x-bind:target="\'_blank\'"', $miRuta[$enlace], "En Mi ruta, {$enlace} abre en la misma pestaña");
            $this->assertStringContainsString('rel="noopener"', $miRuta[$enlace]);
        }

        // Lo que sigue dentro del sistema (Entregar) o abre el teléfono (Llamar) no cambia de pestaña
        foreach (['actual.entregar', 'actual.llamar'] as $enlace) {
            $this->assertArrayHasKey($enlace, $miRuta);
            $this->assertStringNotContainsString('target', $miRuta[$enlace], "En Mi ruta, {$enlace} no tiene que abrir otra pestaña");
        }

        // En el Mapa de domicilios (la oficina): "Abrir la ruta en Google Maps" y la lista para firmar
        $this->actingAs($this->usuario('admin'));
        $mapa = $this->enlaces(Livewire::test(MapaDomicilios::class)->html());

        foreach (['t.url', 'urlLista'] as $enlace) {
            $this->assertArrayHasKey($enlace, $mapa, "El Mapa de domicilios ya no tiene el enlace {$enlace}");
            $this->assertStringContainsString('x-bind:target="\'_blank\'"', $mapa[$enlace], "En el Mapa de domicilios, {$enlace} abre en la misma pestaña");
        }

        $this->assertArrayHasKey('actual.entregar', $mapa);
        $this->assertStringNotContainsString('target', $mapa['actual.entregar']);
    }

    public function test_ningun_boton_de_filament_pierde_su_pestana_nueva(): void
    {
        // El botón de Filament (<x-filament::button tag="a">) solo escribe target="_blank" cuando recibe el enlace desde
        // PHP (:href="$url"). Si el enlace lo pone Alpine (x-bind:href), ese target se pierde sin avisar y el enlace abre
        // en la misma pestaña: tiene que ir también con Alpine, x-bind:target="'_blank'"
        $perdidos = [];

        foreach (File::allFiles(resource_path('views')) as $archivo) {
            preg_match_all('/<x-filament::[\w.-]+\b(?:[^>"]|"[^"]*")*>/s', $archivo->getContents(), $etiquetas);

            foreach ($etiquetas[0] as $etiqueta) {
                $enlaceDeAlpine = preg_match('/\s(?:x-bind:|::)href=/', $etiqueta) === 1;
                $pideOtraPestana = preg_match('/\starget="_blank"/', $etiqueta) === 1;
                $loPoneAlpine = preg_match('/\s(?:x-bind:|::)target=/', $etiqueta) === 1;

                if ($enlaceDeAlpine && $pideOtraPestana && ! $loPoneAlpine) {
                    $perdidos[] = $archivo->getRelativePathname() . ': ' . preg_replace('/\s+/', ' ', $etiqueta);
                }
            }
        }

        $this->assertSame([], $perdidos, 'Estos enlaces piden otra pestaña con target="_blank", pero el enlace lo pone Alpine y el target se pierde: ponlo con x-bind:target="\'_blank\'"');
    }

    /**
     * Las etiquetas <a …> de una página cuyo enlace pone Alpine, por la expresión de su enlace
     * (['actual.llegar' => '<a … x-bind:href="actual.llegar" …>', …]), como las recibe el navegador.
     */
    private function enlaces(string $html): array
    {
        preg_match_all('/<a\b(?:[^>"]|"[^"]*")*>/s', $html, $etiquetas);

        $enlaces = [];

        foreach ($etiquetas[0] as $etiqueta) {
            $etiqueta = html_entity_decode($etiqueta, ENT_QUOTES);

            if (preg_match('/\sx-bind:href="([^"]+)"/', $etiqueta, $enlace) === 1) {
                $enlaces[$enlace[1]] = $etiqueta;
            }
        }

        return $enlaces;
    }
}
