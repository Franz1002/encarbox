<?php

namespace Tests\Feature;

use App\Models\Acceso;
use App\Models\Vendedor;
use App\Services\LogoVendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** La consulta privada de la tienda en línea (mira "Tienda en línea"). */
class TiendaApiTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'clave-de-prueba-de-la-tienda';

    protected function setUp(): void
    {
        parent::setUp();
        config(['encarbox.tienda_token' => self::CLAVE]);
    }

    private function consultar(string $ruta, array $datos = [], ?string $clave = self::CLAVE)
    {
        return $this->postJson("/api/tienda/{$ruta}", $datos, $clave === null ? [] : ['Authorization' => 'Bearer ' . $clave]);
    }

    public function test_sin_clave_en_el_sistema_la_consulta_no_existe(): void
    {
        config(['encarbox.tienda_token' => null]);

        $this->consultar('vendedores/buscar', ['q' => 'Sol'])->assertNotFound();
    }

    public function test_sin_clave_o_con_otra_no_responde_y_la_otra_queda_en_el_registro(): void
    {
        Vendedor::anotar('70000099', 'Tienda Sol');

        $this->consultar('vendedores/buscar', ['q' => 'Sol'], null)->assertForbidden();
        $this->assertSame(0, Acceso::count());

        $this->consultar('vendedores/buscar', ['q' => 'Sol'], 'otra-clave')->assertForbidden();
        $acceso = Acceso::sole();
        $this->assertSame('tienda_clave', $acceso->tipo);
        $this->assertTrue($acceso->sospechoso);

        // También en el encabezado de respaldo
        $this->postJson('/api/tienda/vendedores/buscar', ['q' => 'Sol'], ['X-Encarbox-Clave' => self::CLAVE])->assertOk();
    }

    public function test_busca_por_nombre_o_celular_sin_el_enlace(): void
    {
        $sol = Vendedor::anotar('70000099', 'Tienda Sol');
        Vendedor::anotar('71234567', 'Modas Luna');

        $respuesta = $this->consultar('vendedores/buscar', ['q' => 'sol'])->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'vendedores')
            ->assertJsonPath('vendedores.0.id', $sol->id)
            ->assertJsonPath('vendedores.0.nombre', 'Tienda Sol')
            ->assertJsonPath('vendedores.0.telefono', $sol->telefono)
            ->assertJsonPath('vendedores.0.logo', null);

        $this->assertStringNotContainsString($sol->fresh()->enlace, $respuesta->getContent());

        $this->consultar('vendedores/buscar', ['q' => '7123 4567'])->assertJsonPath('vendedores.0.nombre', 'Modas Luna');
        // Muy corto: nada (saldría media lista)
        $this->consultar('vendedores/buscar', ['q' => 'a'])->assertJsonCount(0, 'vendedores');
    }

    public function test_trae_los_que_pide_por_numero(): void
    {
        $sol = Vendedor::anotar('70000099', 'Tienda Sol');
        $luna = Vendedor::anotar('71234567', 'Modas Luna');
        Vendedor::anotar('72222222', 'Otro');

        $this->consultar('vendedores', ['ids' => [$luna->id, (string) $sol->id, 99999, 'x']])->assertOk()
            ->assertJsonCount(2, 'vendedores')
            ->assertJsonPath('vendedores.0.id', $sol->id)
            ->assertJsonPath('vendedores.1.id', $luna->id);
    }

    public function test_da_el_logo_solo_si_tiene(): void
    {
        Storage::fake('local');
        $sol = Vendedor::anotar('70000099', 'Tienda Sol');

        $this->consultar("vendedores/{$sol->id}/logo")->assertNotFound();
        $this->consultar("vendedores/{$sol->id}/logo", [], 'otra-clave')->assertForbidden();

        $imagen = imagecreatetruecolor(300, 200);
        imagefill($imagen, 0, 0, imagecolorallocate($imagen, 255, 255, 255));
        imagefilledrectangle($imagen, 40, 40, 200, 150, imagecolorallocate($imagen, 200, 30, 30));
        ob_start();
        imagepng($imagen);
        LogoVendedor::guardar($sol, UploadedFile::fake()->createWithContent('logo.png', (string) ob_get_clean()));

        $this->consultar('vendedores', ['ids' => [$sol->id]])->assertJsonPath('vendedores.0.logo', $sol->fresh()->logo);
        $respuesta = $this->consultar("vendedores/{$sol->id}/logo")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame([512, 512], array_slice(getimagesize($respuesta->baseResponse->getFile()->getPathname()), 0, 2));
    }
}
