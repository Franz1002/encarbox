<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Services\SimuladorChat;
use App\Services\TicketImagen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * La imagen del aviso con adornos de Navidad y Año Nuevo (23 de diciembre, a pedido de Franz, 1A): en las fechas del sitio,
 * detrás de todo, y sin tocar el número ni el QR.
 */
class TicketImagenFiestasTest extends TestCase
{
    use RefreshDatabase;

    private Package $paquete;

    protected function setUp(): void
    {
        parent::setUp();
        $this->paquete = SimuladorChat::paquete();
        // TestCase las apaga para las demás pruebas
        config(['encarbox.fiestas' => (require config_path('encarbox.php'))['fiestas']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function el(string $dia, bool $conFiestas = true): string
    {
        Carbon::setTestNow($dia);

        return TicketImagen::png($this->paquete, $conFiestas);
    }

    public function test_cambia_con_las_fechas_del_sitio_y_despues_vuelve_a_la_de_siempre(): void
    {
        $normal = $this->el('2027-01-05 10:00');
        $navidad = $this->el('2026-12-23 10:00');
        $anoNuevo = $this->el('2026-12-27 10:00');

        $this->assertNotSame($normal, $navidad);
        $this->assertNotSame($normal, $anoNuevo);
        $this->assertNotSame($navidad, $anoNuevo);
        $this->assertSame($normal, $this->el('2026-12-21 10:00'));
        // La que mira Meta al crear una plantilla va siempre sin adornos
        $this->assertSame($normal, $this->el('2026-12-23 11:00', conFiestas: false));
        // Dos avisos iguales, la misma imagen; y entra de sobra en los 5 MB de WhatsApp
        $this->assertSame($navidad, $this->el('2026-12-24 18:00'));
        $this->assertLessThan(400 * 1024, max(strlen($navidad), strlen($anoNuevo)));
    }

    public function test_el_numero_y_el_qr_quedan_iguales_punto_por_punto(): void
    {
        $normal = imagecreatefromstring($this->el('2027-01-05 10:00'));

        foreach (['2026-12-23 10:00', '2026-12-28 10:00'] as $dia) {
            $fiesta = imagecreatefromstring($this->el($dia));
            $this->assertSame([TicketImagen::ANCHO, TicketImagen::ALTO], [imagesx($fiesta), imagesy($fiesta)]);

            // Las dos tarjetas blancas, por dentro de sus puntas redondas
            foreach ([[60, 320, 690, 496], [732, 142, 1140, 500]] as [$x1, $y1, $x2, $y2]) {
                for ($y = $y1; $y < $y2; $y += 2) {
                    for ($x = $x1; $x < $x2; $x += 2) {
                        if (imagecolorat($normal, $x, $y) !== imagecolorat($fiesta, $x, $y)) {
                            $this->fail("{$dia}: cambió un punto en {$x}, {$y}");
                        }
                    }
                }
            }
        }

        $this->addToAssertionCount(1);
    }
}
