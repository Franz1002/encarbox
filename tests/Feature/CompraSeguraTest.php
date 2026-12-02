<?php

namespace Tests\Feature;

use App\Filament\Resources\VendedorResource\Pages\ListVendedores;
use App\Models\Vendedor;
use App\Services\CompraSegura;
use App\Services\LogoVendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * La imagen «Compra segura con Encarbox» para los estados de WhatsApp (2 de diciembre, la A4 de las promociones): la de
 * Encarbox, sin vendedor, y la de cada vendedor, con su nombre y su logo (sin logo, sus iniciales). La bajan
 * administradores y caja desde Vendedores.
 */
class CompraSeguraTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    /** @return array{int, int, int} */
    private function pixel(string $png, int $x, int $y): array
    {
        $c = imagecolorat(imagecreatefromstring($png), $x, $y);

        return [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
    }

    private function parecido(array $esperado, array $real, int $margen = 30): void
    {
        foreach ([0, 1, 2] as $canal) {
            $this->assertEqualsWithDelta($esperado[$canal], $real[$canal], $margen, 'Color ' . json_encode($real) . ', se esperaba ' . json_encode($esperado));
        }
    }

    public function test_caja_baja_la_imagen_de_un_vendedor_desde_vendedores(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(ListVendedores::class)
            ->assertActionHasUrl('compra_segura', route('filament.admin.vendedores.compra-segura'))
            ->assertTableActionHasUrl('compra_segura', route('filament.admin.vendedores.compra-segura', ['vendedor' => $vendedor->id]), $vendedor);

        $respuesta = $this->get(route('filament.admin.vendedores.compra-segura', ['vendedor' => $vendedor->id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Content-Disposition', 'attachment; filename="compra-segura-tienda-sol.png"');

        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));

        $png = $respuesta->getContent();
        $this->assertSame([1080, 1920], array_slice(getimagesizefromstring($png), 0, 2));
        // Arriba, sin logo, sus iniciales en un círculo verde (el borde de arriba del círculo, sin letras)
        $this->parecido([0, 224, 160], $this->pixel($png, 540, 212));
        // La tarjeta blanca de las ventajas, y el azul de Encarbox abajo
        $this->parecido([255, 255, 255], $this->pixel($png, 1000, 1300));
        $this->parecido([0, 17, 71], $this->pixel($png, 540, 1880), 6);
    }

    public function test_con_logo_el_circulo_lleva_su_logo(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->actingAs($this->usuario('admin'));

        $logo = imagecreatetruecolor(300, 300);
        imagefill($logo, 0, 0, imagecolorallocate($logo, 255, 255, 255));
        imagefilledellipse($logo, 150, 150, 200, 200, imagecolorallocate($logo, 230, 120, 0));
        ob_start();
        imagepng($logo);
        LogoVendedor::guardar($vendedor, UploadedFile::fake()->createWithContent('logo.png', (string) ob_get_clean()));

        $png = $this->get(route('filament.admin.vendedores.compra-segura', ['vendedor' => $vendedor->id]))->assertOk()->getContent();

        // En el centro del círculo, su logo; en el borde, el blanco del fondo de su logo
        $this->parecido([230, 120, 0], $this->pixel($png, 540, 288));
        $this->parecido([255, 255, 255], $this->pixel($png, 540, 206));
    }

    public function test_la_de_encarbox_va_sin_vendedor(): void
    {
        $this->actingAs($this->usuario('admin'));

        $respuesta = $this->get(route('filament.admin.vendedores.compra-segura'))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="compra-segura-encarbox.png"');

        $this->assertSame([1080, 1920], array_slice(getimagesizefromstring($respuesta->getContent()), 0, 2));
    }

    public function test_la_bajan_administradores_y_caja(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $url = route('filament.admin.vendedores.compra-segura', ['vendedor' => $vendedor->id]);

        $this->get($url)->assertRedirect();

        $this->actingAs($this->usuario('repartidor'));
        $this->get($url)->assertForbidden();

        $this->actingAs($this->usuario('admin'));
        $this->get(route('filament.admin.vendedores.compra-segura', ['vendedor' => 999]))->assertNotFound();
    }

    public function test_lo_que_dice_sale_de_la_configuracion(): void
    {
        // El horario corto, del de la configuración: si cambia, cambia solo
        $this->assertSame('Lun a vie 9:00–19:00 · Sáb 9:00–17:00 · Dom 9:00–14:00', CompraSegura::horario());

        config(['encarbox.sitio.horarios' => [
            ['dias' => 'Lunes a viernes', 'horas' => 'de 8:00 a 19:00', 'semana' => [], 'abre' => '08:00', 'cierra' => '19:00'],
            ['dias' => 'Sábados', 'horas' => 'de 8:30 a 13:00', 'semana' => [], 'abre' => '08:30', 'cierra' => '13:00'],
        ]]);
        $this->assertSame('Lun a vie 8:00–19:00 · Sáb 8:30–13:00', CompraSegura::horario());

        $this->assertSame('TS', CompraSegura::iniciales('Tienda Sol'));
        $this->assertSame('MF', CompraSegura::iniciales('maría  fernández de la Vega'));
        $this->assertSame('ÉX', CompraSegura::iniciales('Éxito 🌟 Xpress'));
        $this->assertSame('', CompraSegura::iniciales('123'));

        $this->assertSame('compra-segura-tienda-sol-cia.png', CompraSegura::nombreArchivo(new Vendedor(['nombre' => 'Tienda Sol & Cía.'])));
        $this->assertSame('compra-segura-encarbox.png', CompraSegura::nombreArchivo(new Vendedor(['nombre' => '🌟'])));
        $this->assertSame('compra-segura-encarbox.png', CompraSegura::nombreArchivo());
    }

    public function test_solo_dice_lo_que_hace_encarbox(): void
    {
        $texto = implode(' ', array_merge(...array_map(fn (array $v): array => array_slice($v, 1), CompraSegura::VENTAJAS)));

        // Nada del pago del producto ni de garantías: «Compra segura» es por la custodia, el aviso y el seguimiento
        foreach (['garant', 'reembols', 'devolvemos su dinero', 'pago seguro', 'contra entrega'] as $promesa) {
            $this->assertStringNotContainsStringIgnoringCase($promesa, $texto);
        }
    }
}
