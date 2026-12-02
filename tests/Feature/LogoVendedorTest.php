<?php

namespace Tests\Feature;

use App\Filament\Resources\VendedorResource\Pages\ListVendedores;
use App\Models\Acceso;
use App\Models\Bitacora;
use App\Models\Vendedor;
use App\Services\LogoVendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El logo de cada vendedor (2 de diciembre, a pedido de Franz): lo sube el personal en Vendedores o él desde su página,
 * y va en el ícono de su app, arriba en su página y en la lista de Vendedores. Sin logo, el cubo de Encarbox.
 */
class LogoVendedorTest extends TestCase
{
    use RefreshDatabase;

    private const ROJO = [220, 30, 40];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    /**
     * Un logo de prueba en PNG: un rectángulo de color sobre un fondo transparente (o del color que se pida), corrido
     * hacia un costado, con mucho borde vacío.
     *
     * @param  array{int, int, int}  $color
     * @param  array{int, int, int}|null  $fondo
     */
    private function logo(array $color = self::ROJO, ?array $fondo = null, string $tipo = 'png'): string
    {
        $imagen = imagecreatetruecolor(600, 400);
        imagealphablending($imagen, false);
        imagesavealpha($imagen, true);
        imagefill($imagen, 0, 0, $fondo === null
            ? imagecolorallocatealpha($imagen, 0, 0, 0, 127)
            : imagecolorallocate($imagen, ...$fondo));
        imagefilledrectangle($imagen, 50, 40, 249, 139, imagecolorallocate($imagen, ...$color));

        ob_start();
        $tipo === 'jpg' ? imagejpeg($imagen, null, 95) : imagepng($imagen);

        return (string) ob_get_clean();
    }

    private function archivo(string $binario, string $nombre = 'logo.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nombre, $binario);
    }

    /** @return array{int, int, int} */
    private function pixel(string $png, int $x, int $y): array
    {
        $imagen = imagecreatefromstring($png);
        $c = imagecolorat($imagen, $x, $y);

        return [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
    }

    private function parecido(array $esperado, array $real, int $margen = 24): void
    {
        foreach ([0, 1, 2] as $canal) {
            $this->assertEqualsWithDelta($esperado[$canal], $real[$canal], $margen, 'Color ' . json_encode($real) . ', se esperaba ' . json_encode($esperado));
        }
    }

    public function test_un_logo_sin_fondo_va_recortado_y_al_centro_sobre_blanco(): void
    {
        $iconos = LogoVendedor::armar($this->logo());

        $this->assertSame(array_keys(LogoVendedor::ICONOS), array_keys($iconos));

        foreach (LogoVendedor::ICONOS as $nombre => $lado) {
            $info = getimagesizefromstring($iconos[$nombre]);
            $this->assertSame([$lado, $lado, 'image/png'], [$info[0], $info[1], $info['mime']], $nombre);
        }

        $icono = $iconos['icono-512'];
        // El borde vacío se fue: el rectángulo quedó al centro, aunque en la imagen estaba arriba a la izquierda
        $this->parecido(self::ROJO, $this->pixel($icono, 256, 256));
        $this->parecido(self::ROJO, $this->pixel($icono, 80, 256));
        // Y alrededor, blanco, con aire para que el celular no le corte las puntas al redondearlo
        $this->parecido([255, 255, 255], $this->pixel($icono, 3, 3));
        $this->parecido([255, 255, 255], $this->pixel($icono, 40, 256));
        // El de Android deja más aire: lo recorta con la forma del celular
        $this->parecido([255, 255, 255], $this->pixel($iconos['icono-maskable-512'], 80, 256));
        $this->parecido(self::ROJO, $this->pixel($iconos['icono-maskable-512'], 256, 256));
    }

    public function test_un_logo_claro_sin_fondo_va_sobre_el_azul(): void
    {
        $icono = LogoVendedor::armar($this->logo([255, 255, 255]))['icono-192'];

        // Sobre blanco no se vería
        $this->parecido([0, 17, 71], $this->pixel($icono, 2, 2), 4);
        $this->parecido([255, 255, 255], $this->pixel($icono, 96, 96), 4);
    }

    public function test_un_logo_con_fondo_de_color_lo_conserva(): void
    {
        $amarillo = [250, 210, 40];
        $icono = LogoVendedor::armar($this->logo([20, 40, 160], $amarillo, 'jpg'))['icono-512'];

        $this->parecido($amarillo, $this->pixel($icono, 4, 4));
        $this->parecido([20, 40, 160], $this->pixel($icono, 256, 256));
    }

    public function test_una_foto_llena_el_icono(): void
    {
        // Sin un fondo parejo: cada esquina de otro color
        $imagen = imagecreatetruecolor(800, 600);
        foreach ([[0, 0, [200, 20, 20]], [400, 0, [20, 200, 20]], [0, 300, [20, 20, 200]], [400, 300, [230, 230, 40]]] as [$x, $y, $color]) {
            imagefilledrectangle($imagen, $x, $y, $x + 399, $y + 299, imagecolorallocate($imagen, ...$color));
        }
        ob_start();
        imagejpeg($imagen, null, 95);
        $icono = LogoVendedor::armar((string) ob_get_clean())['icono-512'];

        // Recortada al centro, de borde a borde: sin el blanco alrededor
        $this->parecido([200, 20, 20], $this->pixel($icono, 4, 4));
        $this->parecido([230, 230, 40], $this->pixel($icono, 507, 507));
    }

    public function test_una_imagen_vacia_o_que_no_se_puede_leer_no_sirve(): void
    {
        $blanca = imagecreatetruecolor(300, 300);
        imagefill($blanca, 0, 0, imagecolorallocate($blanca, 255, 255, 255));
        ob_start();
        imagepng($blanca);
        $vacia = (string) ob_get_clean();

        foreach ([[$vacia, 'La imagen está vacía'], ['no es una imagen', 'No se pudo leer la imagen']] as [$binario, $mensaje]) {
            try {
                LogoVendedor::armar($binario);
                $this->fail('Tendría que rechazarla: ' . $mensaje);
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($mensaje, $e->getMessage());
            }
        }

        $this->assertSame('Tiene que ser una imagen PNG, JPG o WEBP.', LogoVendedor::problema(UploadedFile::fake()->create('logo.pdf', 20, 'application/pdf')));
        $this->assertSame('Tiene que ser una imagen PNG, JPG o WEBP.', LogoVendedor::problema(UploadedFile::fake()->image('logo.gif', 100, 100)));
        $this->assertStringContainsString('pesa más de 5 MB', (string) LogoVendedor::problema(UploadedFile::fake()->image('logo.png', 100, 100)->size(6000)));
        $this->assertNull(LogoVendedor::problema($this->archivo($this->logo())));
    }

    public function test_caja_pone_cambia_y_quita_el_logo_desde_vendedores(): void
    {
        $caja = $this->usuario('cajero', ['name' => 'Ana Pérez']);
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->actingAs($caja);

        Livewire::test(ListVendedores::class)
            ->assertTableActionVisible('logo', $vendedor)
            ->assertTableActionHidden('quitar_logo', $vendedor)
            ->callTableAction('logo', $vendedor, data: ['logo' => $this->archivo($this->logo())])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Logo guardado');

        $vendedor->refresh();
        $primero = $vendedor->logo;

        $this->assertNotNull($primero);
        $this->assertSame($caja->id, $vendedor->logo_por);
        foreach (array_keys(LogoVendedor::ICONOS) as $nombre) {
            Storage::disk('local')->assertExists("vendedores/{$vendedor->id}/{$primero}/{$nombre}.png");
        }
        $this->assertSame('Lo subió Ana el ' . \App\Support\Domicilio::fechaLegible(now()), LogoVendedor::quien($vendedor));
        $this->assertSame('Puso el logo de Tienda Sol', Bitacora::query()->latest('id')->value('descripcion'));

        // En la lista, chiquito al lado de su nombre
        Livewire::test(ListVendedores::class)
            ->assertTableColumnStateSet('logo_imagen', LogoVendedor::urlPanel($vendedor), $vendedor)
            ->assertTableActionVisible('quitar_logo', $vendedor)
            // Uno nuevo reemplaza al de antes, y la carpeta del de antes se borra
            ->callTableAction('logo', $vendedor, data: ['logo' => $this->archivo($this->logo([10, 120, 60]))])
            ->assertNotified('Logo guardado');

        $vendedor->refresh();
        $this->assertNotSame($primero, $vendedor->logo);
        Storage::disk('local')->assertMissing("vendedores/{$vendedor->id}/{$primero}");
        Storage::disk('local')->assertExists("vendedores/{$vendedor->id}/{$vendedor->logo}/icono-512.png");
        $this->assertSame('Cambió el logo de Tienda Sol', Bitacora::query()->latest('id')->value('descripcion'));

        $segundo = $vendedor->logo;

        Livewire::test(ListVendedores::class)
            ->callTableAction('quitar_logo', $vendedor)
            ->assertNotified('Logo quitado');

        $vendedor->refresh();
        $this->assertNull($vendedor->logo);
        Storage::disk('local')->assertMissing("vendedores/{$vendedor->id}/{$segundo}");
        $this->assertSame('Quitó el logo de Tienda Sol', Bitacora::query()->latest('id')->value('descripcion'));
        $this->assertNull(LogoVendedor::urlPanel($vendedor));
    }

    public function test_en_vendedores_solo_se_aceptan_imagenes(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        Livewire::test(ListVendedores::class)
            ->callTableAction('logo', $vendedor, data: ['logo' => UploadedFile::fake()->create('logo.pdf', 20, 'application/pdf')])
            ->assertHasTableActionErrors(['logo']);

        $this->assertNull($vendedor->refresh()->logo);
    }

    public function test_el_vendedor_pone_y_quita_su_logo_desde_su_pagina(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        // Sin logo: el círculo que invita a ponerlo, y su app con el cubo de Encarbox
        $this->get($vendedor->url())->assertOk()->assertSee('Ponga el logo de su tienda')->assertDontSee('Quitar mi logo');
        $this->assertStringContainsString('/img/pwa/icono-512.png', $this->get(route('vendedor.manifiesto', ['enlace' => $vendedor->enlace]))->json('icons.1.src'));

        $this->post(route('vendedor.logo', ['enlace' => $vendedor->enlace]), ['logo' => $this->archivo($this->logo())])
            ->assertRedirect($vendedor->url())
            ->assertSessionHas('logo_aviso');

        $vendedor->refresh();
        $this->assertNotNull($vendedor->logo);
        // Lo puso él: queda en el vendedor, no en la bitácora (que es del personal)
        $this->assertNull($vendedor->logo_por);
        $this->assertStringStartsWith('Lo puso el vendedor desde su página', (string) LogoVendedor::quien($vendedor));
        $this->assertSame(0, Bitacora::count());

        // Su página lo muestra arriba y en la pestaña, y su app lo usa de ícono
        $icono = LogoVendedor::url($vendedor, 'icono-192');
        $this->assertStringContainsString('v=' . $vendedor->logo, $icono);
        $this->get($vendedor->url())->assertOk()
            ->assertSee('Cambiar mi logo')
            ->assertSee('Quitar mi logo')
            ->assertSee(e($icono), false)
            ->assertSee(e(LogoVendedor::url($vendedor, 'icono-180')), false);

        $manifiesto = $this->get(route('vendedor.manifiesto', ['enlace' => $vendedor->enlace]))->json('icons');
        $this->assertSame(['any', 'any', 'maskable'], array_column($manifiesto, 'purpose'));
        $this->assertSame(LogoVendedor::url($vendedor, 'icono-maskable-512'), $manifiesto[2]['src']);

        // El ícono se pide sin sesión, con su enlace
        $respuesta = $this->get(LogoVendedor::url($vendedor, 'icono-512'))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertStringContainsString('private', (string) $respuesta->headers->get('Cache-Control'));
        $this->assertSame([512, 512], array_slice(getimagesize($respuesta->getFile()->getPathname()), 0, 2));

        $this->post(route('vendedor.logo.quitar', ['enlace' => $vendedor->enlace]))
            ->assertRedirect($vendedor->url())
            ->assertSessionHas('logo_aviso', 'Quitamos su logo: su página vuelve a llevar el de Encarbox.');

        $this->assertNull($vendedor->refresh()->logo);
        $this->get($icono)->assertNotFound();
        $this->assertStringContainsString('/img/pwa/icono-maskable-512.png', $this->get(route('vendedor.manifiesto', ['enlace' => $vendedor->enlace]))->json('icons.2.src'));
    }

    public function test_si_su_logo_no_sirve_su_pagina_le_dice_por_que(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        $this->from($vendedor->url())
            ->post(route('vendedor.logo', ['enlace' => $vendedor->enlace]), ['logo' => UploadedFile::fake()->create('logo.pdf', 20, 'application/pdf')])
            ->assertRedirect($vendedor->url())
            ->assertSessionHasErrors(['logo' => 'Tiene que ser una imagen PNG, JPG o WEBP.'], null, 'logo');

        $this->post(route('vendedor.logo', ['enlace' => $vendedor->enlace]))
            ->assertSessionHasErrors(['logo' => 'Elija la imagen de su logo.'], null, 'logo');

        $this->assertNull($vendedor->refresh()->logo);

        // De vuelta en su página, el recuadro queda abierto y lo dice
        $this->followingRedirects()
            ->post(route('vendedor.logo', ['enlace' => $vendedor->enlace]), ['logo' => UploadedFile::fake()->create('logo.pdf', 20, 'application/pdf')])
            ->assertOk()
            ->assertSee('<details class="ven-logo"  open >', false)
            ->assertSee('<p class="ven-logo__error" id="logo-error">Tiene que ser una imagen PNG, JPG o WEBP.</p>', false);
    }

    public function test_los_iconos_y_el_logo_piden_un_enlace_de_verdad(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $otro = str_repeat('a', 20);

        // Sin logo, su ícono no existe
        $this->get(route('vendedor.icono', ['enlace' => $vendedor->enlace, 'archivo' => 'icono-192']))->assertNotFound();
        $this->assertSame(0, Acceso::count());

        // Un enlace que no existe da 404 y va al registro de accesos, como su página
        $this->get(route('vendedor.icono', ['enlace' => $otro, 'archivo' => 'icono-192']))->assertNotFound();
        $this->post(route('vendedor.logo', ['enlace' => $otro]), ['logo' => $this->archivo($this->logo())])->assertNotFound();
        $this->assertSame(['vendedor_fallido', 'vendedor_fallido'], Acceso::query()->pluck('tipo')->all());
        Storage::disk('local')->assertMissing('vendedores');
    }

    public function test_en_el_panel_su_logo_se_ve_con_sesion_y_permiso(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->actingAs($this->usuario('cajero'));
        LogoVendedor::guardar($vendedor, $this->archivo($this->logo()));
        $url = LogoVendedor::urlPanel($vendedor);

        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');

        $this->actingAs($this->usuario('repartidor'));
        $this->get($url)->assertForbidden();

        auth()->logout();
        $this->get($url)->assertRedirect();
    }
}
