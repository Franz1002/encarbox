<?php

namespace Tests\Feature;

use App\Filament\Pages\MapaDomicilios;
use App\Filament\Pages\MiRuta;
use App\Filament\Resources\IncidenciaResource;
use App\Filament\Resources\IncidenciaResource\Pages\ListIncidencias;
use App\Filament\Resources\PackageResource\Pages\ListPackages;
use App\Models\Incidencia;
use App\Models\Package;
use App\Models\User;
use App\Models\Vendedor;
use App\Services\Incidencias;
use App\Services\Recojos;
use App\Support\Permisos;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Las incidencias y reclamos (parte 6 del plan), como las aprobó Franz el 18 de noviembre: un problema con un paquete,
 * con el problema, qué pasó, quién avisó y hasta 3 fotos privadas. Anotan todos (el repartidor, en sus paquetes, desde
 * Mi ruta); la lista la ven administradores y caja, con las abiertas primero y un número rojo en el menú; resolverlas
 * es de los administradores. No hay reclamos desde la web.
 */
class IncidenciasTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $caja;

    private User $repartidor;

    private User $otroRepartidor;

    protected function setUp(): void
    {
        parent::setUp();
        // Un miércoles a media tarde
        Carbon::setTestNow('2026-11-18 15:30:00');
        Storage::fake('local');

        $this->admin = $this->usuario('admin', ['name' => 'Franz']);
        $this->caja = $this->usuario('cajero', ['name' => 'Ana Caja']);
        $this->repartidor = $this->usuario('repartidor', ['name' => 'Juan Pérez']);
        $this->otroRepartidor = $this->usuario('repartidor', ['name' => 'Repartidor dos']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un domicilio en camino, de un repartidor, con ubicación. */
    private function enRuta(User $de, string $telefono = '+59170000001'): Package
    {
        return $this->paquete(['destinatario_telefono' => $telefono, 'destinatario_nombre' => 'María López'], [
            'domicilio' => true,
            'domicilio_estado' => 'en_ruta',
            'domicilio_monto' => 15,
            'domicilio_pagado_at' => now(),
            'almacenaje_pagado' => 3,
            'domicilio_fecha' => now()->toDateString(),
            'domicilio_repartidor_id' => $de->id,
            'domicilio_repartidor' => $de->name,
            'domicilio_lat' => -17.39,
            'domicilio_lng' => -66.16,
        ]);
    }

    /** Lo mínimo que pide el formulario. */
    private function datos(array $cambios = []): array
    {
        return $cambios + ['tipo' => 'danado', 'aviso' => 'destinatario', 'descripcion' => 'La caja llegó mojada'];
    }

    private function incidencia(Package $paquete, array $datos = [], ?User $quien = null): Incidencia
    {
        $datos += ['tipo' => 'danado', 'aviso' => 'destinatario', 'descripcion' => 'La caja llegó mojada', 'fotos' => []];

        return Incidencias::anotar($paquete, $datos['tipo'], $datos['aviso'], $datos['descripcion'], $datos['fotos'], $quien ?? $this->caja);
    }

    /**
     * Una foto como la guarda un celular: los píxeles de costado (una franja roja a la izquierda), el giro aparte
     * (Orientation = 6: mostrarla girada 90° a la derecha) y dónde se tomó (GPS, aquí solo "Sur"). GD no escribe esos
     * datos: van a mano, en un bloque EXIF mínimo, justo después del comienzo del JPEG.
     */
    private function fotoDeCelular(): UploadedFile
    {
        $imagen = imagecreatetruecolor(80, 60);
        imagefill($imagen, 0, 0, imagecolorallocate($imagen, 230, 230, 230));
        imagefilledrectangle($imagen, 0, 0, 19, 59, imagecolorallocate($imagen, 200, 30, 30));
        ob_start();
        imagejpeg($imagen, null, 90);
        $jpeg = (string) ob_get_clean();

        // TIFF (II = de atrás para adelante): el primer bloque con Orientation y dónde está el del GPS; el del GPS, con "S"
        $primero = pack('v', 2)
            . pack('vvVv', 0x0112, 3, 1, 6) . pack('v', 0)
            . pack('vvVV', 0x8825, 4, 1, 8 + 2 + 2 * 12 + 4)
            . pack('V', 0);
        $gps = pack('v', 1) . pack('vvV', 0x0001, 2, 2) . "S\0\0\0" . pack('V', 0);
        $exif = "Exif\0\0" . 'II' . pack('v', 42) . pack('V', 8) . $primero . $gps;

        $ruta = tempnam(sys_get_temp_dir(), 'foto');
        file_put_contents($ruta, substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));

        return new UploadedFile($ruta, 'celular.jpg', 'image/jpeg', null, true);
    }

    /** Lo que devuelve un método de la página, como lo recibe su JavaScript. */
    private function devuelve(Testable $pagina, string $metodo, mixed ...$argumentos): mixed
    {
        $valor = null;
        $pagina->call($metodo, ...$argumentos)->assertReturned(function ($datos) use (&$valor) {
            $valor = $datos;

            return true;
        });

        return $valor;
    }

    public function test_caja_anota_una_incidencia_desde_paquetes_con_sus_fotos(): void
    {
        $paquete = $this->paquete(['destinatario_nombre' => 'María López']);

        $this->actingAs($this->caja);

        Livewire::test(ListPackages::class)
            ->assertTableActionVisible('anotar_incidencia', $paquete)
            ->callTableAction('anotar_incidencia', $paquete, data: $this->datos([
                'descripcion' => "  La caja llegó mojada y la ropa está manchada  \n",
                'fotos' => [UploadedFile::fake()->image('caja.jpg', 2000, 1500), UploadedFile::fake()->image('etiqueta.png', 600, 800)],
            ]))
            ->assertHasNoTableActionErrors()
            ->assertNotified('Incidencia anotada');

        $incidencia = Incidencia::sole();

        $this->assertSame($paquete->id, $incidencia->package_id);
        $this->assertSame($paquete->codigo, $incidencia->codigo);
        $this->assertSame('danado', $incidencia->tipo);
        $this->assertSame('destinatario', $incidencia->aviso);
        $this->assertSame('La caja llegó mojada y la ropa está manchada', $incidencia->descripcion);
        $this->assertSame(Incidencia::ABIERTA, $incidencia->estado);
        $this->assertSame($this->caja->id, $incidencia->anotada_por);

        // Las dos fotos, fuera de la carpeta pública, en su carpeta y con la extensión de lo que son de verdad
        $this->assertCount(2, $incidencia->fotos);
        $this->assertStringStartsWith('incidencias/' . $incidencia->id . '/foto-1-', $incidencia->fotos[0]);
        $this->assertStringEndsWith('.jpg', $incidencia->fotos[0]);
        $this->assertStringStartsWith('incidencias/' . $incidencia->id . '/foto-2-', $incidencia->fotos[1]);
        $this->assertStringEndsWith('.png', $incidencia->fotos[1]);
        Storage::disk('local')->assertExists($incidencia->fotos);

        // La lista del paquete la trae, y el número rojo del menú la cuenta
        $this->assertTrue($paquete->incidencias()->whereKey($incidencia->id)->exists());
        $this->assertSame('1', IncidenciaResource::getNavigationBadge());
        $this->assertSame('danger', IncidenciaResource::getNavigationBadgeColor());
    }

    public function test_sin_fotos_tambien_se_anota(): void
    {
        $paquete = $this->paquete();

        $this->actingAs($this->admin);

        Livewire::test(ListPackages::class)
            ->callTableAction('anotar_incidencia', $paquete, data: $this->datos(['tipo' => 'perdido', 'aviso' => 'remitente', 'descripcion' => 'El remitente dice que nunca llegó']))
            ->assertHasNoTableActionErrors()
            ->assertNotified('Incidencia anotada');

        $incidencia = Incidencia::sole();
        $this->assertSame('perdido', $incidencia->tipo);
        $this->assertSame('remitente', $incidencia->aviso);
        $this->assertNull($incidencia->fotos);
        $this->assertSame([], Incidencias::urlsFotos($incidencia));
    }

    public function test_el_formulario_pide_lo_que_falta_en_espanol(): void
    {
        $paquete = $this->paquete();

        $this->actingAs($this->caja);

        Livewire::test(ListPackages::class)
            ->callTableAction('anotar_incidencia', $paquete, data: ['tipo' => null, 'aviso' => null, 'descripcion' => ''])
            ->assertHasTableActionErrors([
                'tipo' => 'Elige el problema.',
                'aviso' => 'Elige quién avisó.',
                'descripcion' => 'Escribe qué pasó.',
            ]);

        // Un problema o un aviso que no está en la lista tampoco pasa
        Livewire::test(ListPackages::class)
            ->callTableAction('anotar_incidencia', $paquete, data: $this->datos(['tipo' => 'robado', 'aviso' => 'vecino']))
            ->assertHasTableActionErrors(['tipo' => 'Elige una de las opciones.', 'aviso' => 'Elige una de las opciones.']);

        // Más de 1.000 letras
        Livewire::test(ListPackages::class)
            ->callTableAction('anotar_incidencia', $paquete, data: $this->datos(['descripcion' => str_repeat('a', 1001)]))
            ->assertHasTableActionErrors(['descripcion' => 'Puede tener hasta 1000 letras.']);

        $this->assertSame(0, Incidencia::count());
    }

    public function test_solo_se_aceptan_fotos(): void
    {
        $paquete = $this->paquete();

        $this->actingAs($this->caja);

        $pagina = Livewire::test(ListPackages::class)
            ->callTableAction('anotar_incidencia', $paquete, data: $this->datos([
                'fotos' => [UploadedFile::fake()->create('reclamo.pdf', 50, 'application/pdf')],
            ]));

        $this->assertSame('Las fotos tienen que ser JPG, PNG o WEBP.', $pagina->errors()->first('mountedTableActionsData.0.fotos'));
        $this->assertSame(0, Incidencia::count());
        $this->assertSame([], Storage::disk('local')->allFiles('incidencias'));

        // Más de tres, tampoco
        Livewire::test(ListPackages::class)
            ->callTableAction('anotar_incidencia', $paquete, data: $this->datos([
                'fotos' => array_map(fn (int $i) => UploadedFile::fake()->image("foto{$i}.jpg", 400, 300), range(1, 4)),
            ]))
            ->assertHasTableActionErrors(['fotos']);

        $this->assertSame(0, Incidencia::count());
    }

    public function test_el_servicio_revisa_todo_antes_de_guardar(): void
    {
        $paquete = $this->paquete();
        $foto = fn (): UploadedFile => UploadedFile::fake()->image('foto.jpg', 400, 300);

        $casos = [
            ['Elige el problema.', ['tipo' => 'robado']],
            ['Elige quién avisó.', ['aviso' => 'vecino']],
            ['Escribe qué pasó.', ['descripcion' => "   \n "]],
            ['Lo que pasó tiene que caber en 1000 letras.', ['descripcion' => str_repeat('a', 1001)]],
            ['Como mucho 3 fotos.', ['fotos' => [$foto(), $foto(), $foto(), $foto()]]],
            ['Las fotos tienen que ser JPG, PNG o WEBP.', ['fotos' => [UploadedFile::fake()->create('nota.txt', 1, 'text/plain')]]],
            // Una imagen de verdad, pero en otro formato
            ['Las fotos tienen que ser JPG, PNG o WEBP.', ['fotos' => [UploadedFile::fake()->image('animada.gif', 400, 300)]]],
            ['Una foto pesa demasiado: el máximo es 10 MB.', ['fotos' => [UploadedFile::fake()->image('enorme.jpg', 400, 300)->size(10001)]]],
        ];

        foreach ($casos as [$mensaje, $cambio]) {
            try {
                $this->incidencia($paquete, $cambio);
                $this->fail('Tenía que rechazar: ' . $mensaje);
            } catch (InvalidArgumentException $e) {
                $this->assertSame($mensaje, $e->getMessage());
            }
        }

        // Lo que no es un archivo subido no se toma como foto
        $sinFotos = $this->incidencia($paquete, ['fotos' => ['incidencias/1/otra.jpg', null]]);
        $this->assertNull($sinFotos->fotos);

        // Justo 1.000 letras y justo 3 fotos, sí
        $alLimite = $this->incidencia($paquete, ['descripcion' => str_repeat('a', 1000), 'fotos' => [$foto(), $foto(), $foto()]]);
        $this->assertCount(3, $alLimite->fotos);

        $this->assertSame(2, Incidencia::count());

        // Resolverla sin escribir cómo, tampoco
        try {
            Incidencias::resolver($sinFotos, "  \n ", $this->admin);
            $this->fail('Tenía que pedir cómo se resolvió');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Escribe cómo se resolvió.', $e->getMessage());
        }

        $this->assertTrue($sinFotos->fresh()->abierta());
    }

    public function test_si_una_foto_no_se_puede_guardar_no_queda_nada_a_medias(): void
    {
        $paquete = $this->paquete();

        // Un disco que acepta la primera foto y no la segunda (lleno, sin permiso)
        $disco = Storage::disk('local');
        Storage::set('local', new class($disco->getDriver(), $disco->getAdapter(), $disco->getConfig()) extends FilesystemAdapter
        {
            public function put($path, $contents, $options = [])
            {
                return str_contains((string) $path, '/foto-2-') ? false : parent::put($path, $contents, $options);
            }

            public function putFileAs($path, $file, $name = null, $options = [])
            {
                return str_contains((string) $name, 'foto-2-') ? false : parent::putFileAs($path, $file, $name, $options);
            }
        });

        try {
            $this->incidencia($paquete, ['fotos' => [UploadedFile::fake()->image('buena.jpg', 400, 300), UploadedFile::fake()->image('mala.jpg', 400, 300)]]);
            $this->fail('Tenía que avisar que no se pudieron guardar las fotos');
        } catch (RuntimeException $e) {
            $this->assertSame('No se pudieron guardar las fotos. Vuelve a intentarlo.', $e->getMessage());
        }

        $this->assertSame(0, Incidencia::count());
        $this->assertSame([], Storage::disk('local')->allFiles('incidencias'));
    }

    public function test_las_fotos_se_guardan_derechas_y_sin_los_datos_de_la_camara(): void
    {
        $foto = $this->fotoDeCelular();

        // La foto de prueba trae el giro y el GPS, como la de un celular
        $datos = exif_read_data($foto->getRealPath());
        $this->assertSame(6, $datos['Orientation']);
        $this->assertSame('S', $datos['GPSLatitudeRef']);

        $incidencia = $this->incidencia($this->paquete(), ['fotos' => [$foto]]);
        $guardada = Storage::disk('local')->path($incidencia->fotos[0]);

        // Derecha: de 60 de ancho por 80 de alto, con la franja roja arriba
        $this->assertSame([60, 80], array_slice(getimagesize($guardada), 0, 2));
        $imagen = imagecreatefromjpeg($guardada);
        $rojo = function (int $x, int $y) use ($imagen): bool {
            $color = imagecolorat($imagen, $x, $y);

            return ($color >> 16 & 0xFF) > 150 && ($color >> 8 & 0xFF) < 100;
        };
        $this->assertTrue($rojo(30, 5));
        $this->assertFalse($rojo(5, 70));

        // Y sin los datos de la cámara
        $guardados = @exif_read_data($guardada) ?: [];
        $this->assertArrayNotHasKey('GPSLatitudeRef', $guardados);
        $this->assertArrayNotHasKey('Orientation', $guardados);
    }

    public function test_el_repartidor_anota_desde_mi_ruta_solo_en_sus_paquetes(): void
    {
        $mio = $this->enRuta($this->repartidor);
        $ajeno = $this->enRuta($this->otroRepartidor, '+59170000002');
        Recojos::programar(Vendedor::anotar('70000099', 'Tienda Sol'), '2026-11-18', $this->repartidor->id, null, $this->admin);

        $this->actingAs($this->repartidor);

        // En su ruta, cada paquete trae el botón; el recojo no (no es un paquete)
        $pagina = Livewire::test(MiRuta::class);
        $datos = collect($this->devuelve($pagina, 'misDomicilios', '2026-11-18'));
        $this->assertTrue($datos->firstWhere('id', $mio->id)['incidencia']);
        $this->assertFalse($datos->firstWhere('tipo', 'recojo')['incidencia']);

        $pagina->assertActionVisible('anotarIncidencia')
            ->callAction('anotarIncidencia', data: $this->datos([
                'tipo' => 'faltante',
                'aviso' => 'personal',
                'descripcion' => 'Al entregarlo, la cinta estaba cortada',
                'fotos' => [UploadedFile::fake()->image('cinta.jpg', 1200, 900)],
            ]), arguments: ['paquete' => $mio->id])
            ->assertHasNoActionErrors()
            ->assertNotified('Incidencia anotada');

        $incidencia = Incidencia::sole();
        $this->assertSame($mio->id, $incidencia->package_id);
        $this->assertSame($this->repartidor->id, $incidencia->anotada_por);
        $this->assertCount(1, $incidencia->fotos);

        // En uno que no es suyo, no: ni al abrir la ventana ni enviándola directo
        Livewire::test(MiRuta::class)
            ->mountAction('anotarIncidencia', ['paquete' => $ajeno->id])
            ->assertNotified('Tu rol no puede hacer eso');

        Livewire::test(MiRuta::class)
            ->callAction('anotarIncidencia', data: $this->datos(), arguments: ['paquete' => $ajeno->id]);

        // Ni cambiando el paquete con la ventana ya abierta (armando el pedido a mano): ni siquiera ve de quién es
        Livewire::test(MiRuta::class)
            ->mountAction('anotarIncidencia', ['paquete' => $mio->id])
            ->assertSee($mio->codigo)
            ->set('mountedActionsArguments.0.paquete', $ajeno->id)
            ->assertDontSee($ajeno->codigo)
            ->setActionData($this->datos())
            ->call('callMountedAction')
            ->assertForbidden();

        $this->assertSame(1, Incidencia::count());
        $this->assertFalse(Permisos::puedeAnotarIncidencia($ajeno, $this->repartidor));
        $this->assertFalse(Permisos::puedeAnotarIncidencia($this->paquete(), $this->repartidor));
    }

    public function test_un_paquete_entregado_tambien_admite_una_incidencia(): void
    {
        $mio = $this->enRuta($this->repartidor);
        $mio->forceFill(['estado' => 'entregado', 'domicilio_estado' => 'entregado', 'fecha_entrega' => now(), 'entregado_por' => $this->repartidor->id])->save();

        $this->actingAs($this->repartidor);

        Livewire::test(MiRuta::class)
            ->callAction('anotarIncidencia', data: $this->datos(['tipo' => 'otra_persona', 'descripcion' => 'Lo recibió el vecino']), arguments: ['paquete' => $mio->id])
            ->assertNotified('Incidencia anotada');

        $this->assertSame('otra_persona', Incidencia::sole()->tipo);
    }

    public function test_caja_anota_desde_el_mapa_en_cualquier_paquete(): void
    {
        $paquete = $this->enRuta($this->repartidor);

        $this->actingAs($this->caja);

        $pagina = Livewire::test(MapaDomicilios::class);
        $datos = collect($this->devuelve($pagina, 'cargar', '2026-11-18', null));
        $this->assertTrue($datos->firstWhere('id', $paquete->id)['incidencia']);

        $pagina->callAction('anotarIncidencia', data: $this->datos(['tipo' => 'demora', 'descripcion' => 'El cliente esperó desde la mañana']), arguments: ['paquete' => $paquete->id])
            ->assertNotified('Incidencia anotada');

        $this->assertSame($this->caja->id, Incidencia::sole()->anotada_por);

        // Un paquete que ya no está
        Livewire::test(MapaDomicilios::class)
            ->mountAction('anotarIncidencia', ['paquete' => 999999])
            ->assertNotified('Ese paquete ya no está');
    }

    public function test_quien_puede_anotar(): void
    {
        $paquete = $this->paquete();
        $suyo = $this->enRuta($this->repartidor);
        $inactivo = $this->usuario('cajero', ['activo' => false]);

        $this->assertTrue(Permisos::puedeAnotarIncidencia($paquete, $this->admin));
        $this->assertTrue(Permisos::puedeAnotarIncidencia($paquete, $this->caja));
        $this->assertTrue(Permisos::puedeAnotarIncidencia($suyo, $this->repartidor));
        $this->assertFalse(Permisos::puedeAnotarIncidencia($suyo, $this->otroRepartidor));
        $this->assertFalse(Permisos::puedeAnotarIncidencia($paquete, $this->repartidor));
        $this->assertFalse(Permisos::puedeAnotarIncidencia($paquete, $inactivo));
    }

    public function test_el_administrador_resuelve_y_puede_volver_a_abrir(): void
    {
        $incidencia = $this->incidencia($this->paquete());

        $this->actingAs($this->admin);

        $pagina = Livewire::test(ListIncidencias::class)
            ->assertTableActionVisible('resolver', $incidencia)
            ->assertTableActionHidden('reabrir', $incidencia)
            // Sin escribir cómo, no
            ->callTableAction('resolver', $incidencia, data: ['resolucion' => ''])
            ->assertHasTableActionErrors(['resolucion' => 'Escribe cómo se resolvió.']);

        $this->assertTrue($incidencia->fresh()->abierta());

        Carbon::setTestNow('2026-11-19 09:10:00');

        // La lista se vuelve a cargar, para que el número rojo del menú quede al día
        $pagina->callTableAction('resolver', $incidencia, data: ['resolucion' => '  Se le devolvió el costo del envío  '])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Incidencia resuelta')
            ->assertRedirect(IncidenciaResource::getUrl())
            ->assertTableActionHidden('resolver', $incidencia->getKey())
            ->assertTableActionVisible('reabrir', $incidencia->getKey());

        $incidencia->refresh();
        $this->assertSame(Incidencia::RESUELTA, $incidencia->estado);
        $this->assertSame('Se le devolvió el costo del envío', $incidencia->resolucion);
        $this->assertSame($this->admin->id, $incidencia->resuelta_por);
        $this->assertSame('2026-11-19 09:10:00', $incidencia->resuelta_at->format('Y-m-d H:i:s'));
        $this->assertSame('19 de noviembre a las 09:10, por Franz', Incidencias::resuelta($incidencia));
        $this->assertNull(IncidenciaResource::getNavigationBadge());

        // Dos veces no cuenta: la primera se queda
        $this->assertFalse(Incidencias::resolver($incidencia, 'Otra cosa', $this->caja));

        $this->assertSame($this->admin->id, $incidencia->fresh()->resuelta_por);

        // Volver a abrir (con la lista ya cargada de nuevo): sin fecha ni quién, pero lo escrito queda para la próxima vez
        Livewire::test(ListIncidencias::class)
            ->callTableAction('reabrir', $incidencia->getKey())
            ->assertNotified('Incidencia abierta otra vez')
            ->assertRedirect(IncidenciaResource::getUrl());

        $incidencia->refresh();
        $this->assertTrue($incidencia->abierta());
        $this->assertNull($incidencia->resuelta_at);
        $this->assertNull($incidencia->resuelta_por);
        $this->assertNull(Incidencias::resuelta($incidencia));
        $this->assertSame('1', IncidenciaResource::getNavigationBadge());
        $this->assertFalse(Incidencias::reabrir($incidencia));

        Livewire::test(ListIncidencias::class)
            ->mountTableAction('resolver', $incidencia)
            ->assertTableActionDataSet(['resolucion' => 'Se le devolvió el costo del envío']);
    }

    public function test_caja_ve_la_lista_pero_no_resuelve(): void
    {
        $incidencia = $this->incidencia($this->paquete());

        $this->actingAs($this->caja);

        // No ve el botón, y si lo pide igual (armando el pedido a mano), la ventana no se abre
        Livewire::test(ListIncidencias::class)
            ->assertCanSeeTableRecords([$incidencia])
            ->assertTableActionHidden('resolver', $incidencia)
            ->call('mountTableAction', 'resolver', (string) $incidencia->getKey())
            ->assertSet('mountedTableActions', [])
            ->call('callMountedTableAction');

        $this->assertTrue($incidencia->fresh()->abierta());

        Incidencias::resolver($incidencia, 'Resuelta por el administrador', $this->admin);

        Livewire::test(ListIncidencias::class)
            ->assertTableActionHidden('reabrir', $incidencia->getKey())
            ->call('mountTableAction', 'reabrir', (string) $incidencia->getKey())
            ->assertSet('mountedTableActions', []);

        $this->assertFalse($incidencia->fresh()->abierta());
    }

    public function test_las_abiertas_van_primero_y_dentro_las_mas_nuevas(): void
    {
        $paquete = $this->paquete();

        Carbon::setTestNow('2026-11-18 09:00:00');
        $vieja = $this->incidencia($paquete, ['descripcion' => 'La más vieja, abierta']);
        Carbon::setTestNow('2026-11-18 10:00:00');
        $nueva = $this->incidencia($paquete, ['descripcion' => 'La más nueva de las abiertas']);
        Carbon::setTestNow('2026-11-18 11:00:00');
        $resuelta = $this->incidencia($paquete, ['descripcion' => 'La más nueva de todas, ya resuelta']);
        Incidencias::resolver($resuelta, 'Listo', $this->admin);

        $this->actingAs($this->admin);

        Livewire::test(ListIncidencias::class)
            ->assertCanSeeTableRecords([$nueva, $vieja, $resuelta], inOrder: true)
            ->assertSee('La más nueva de las abiertas')
            ->filterTable('estado', Incidencia::RESUELTA)
            ->assertCanSeeTableRecords([$resuelta])
            ->assertCanNotSeeTableRecords([$nueva, $vieja]);

        $this->assertSame('2', IncidenciaResource::getNavigationBadge());
    }

    public function test_al_resolver_la_lista_vuelve_con_su_filtro_y_su_busqueda(): void
    {
        $incidencia = $this->incidencia($this->paquete());

        $this->actingAs($this->admin);

        Livewire::test(ListIncidencias::class)
            ->filterTable('estado', Incidencia::ABIERTA)
            ->searchTable($incidencia->codigo)
            ->callTableAction('resolver', $incidencia, data: ['resolucion' => 'Listo'])
            ->assertRedirect(IncidenciaResource::getUrl('index', [
                'tableFilters' => ['estado' => ['value' => Incidencia::ABIERTA]],
                'tableSearch' => $incidencia->codigo,
            ]));
    }

    public function test_la_lista_es_de_administradores_y_caja(): void
    {
        $this->actingAs($this->repartidor)->get(IncidenciaResource::getUrl())->assertForbidden();
        $this->actingAs($this->caja)->get(IncidenciaResource::getUrl())->assertOk()->assertSee('No hay incidencias');
    }

    public function test_el_menu_del_administrador_muestra_las_abiertas_en_rojo(): void
    {
        $this->incidencia($this->paquete());
        $this->incidencia($this->paquete());

        $this->actingAs($this->admin)->get(IncidenciaResource::getUrl())
            ->assertOk()
            ->assertSee('Incidencias abiertas')
            ->assertSee('Se anotan desde el paquete');
    }

    public function test_el_menu_del_repartidor_no_tiene_incidencias(): void
    {
        $this->actingAs($this->repartidor)->get(MiRuta::getUrl())
            ->assertOk()
            ->assertDontSee(IncidenciaResource::getUrl());
    }

    public function test_las_fotos_se_ven_solo_con_sesion_y_permiso(): void
    {
        $incidencia = $this->incidencia($this->paquete(), ['fotos' => [UploadedFile::fake()->image('caja.jpg', 400, 300)]]);
        $url = route('filament.admin.incidencia.foto', ['incidencia' => $incidencia->id, 'foto' => 1]);

        $this->assertSame([$url], Incidencias::urlsFotos($incidencia));

        $respuesta = $this->actingAs($this->admin)->get($url)->assertOk();
        $this->assertSame('image/jpeg', $respuesta->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $respuesta->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $respuesta->headers->get('X-Content-Type-Options'));

        $this->actingAs($this->caja)->get($url)->assertOk();
        $this->actingAs($this->repartidor)->get($url)->assertForbidden();

        // La que no tiene, o la de una incidencia que no existe
        $this->actingAs($this->admin)->get(route('filament.admin.incidencia.foto', ['incidencia' => $incidencia->id, 'foto' => 2]))->assertNotFound();
        $this->actingAs($this->admin)->get(route('filament.admin.incidencia.foto', ['incidencia' => $incidencia->id, 'foto' => 0]))->assertNotFound();
        $this->actingAs($this->admin)->get(route('filament.admin.incidencia.foto', ['incidencia' => 999, 'foto' => 1]))->assertNotFound();
    }

    public function test_sin_sesion_las_fotos_piden_entrar(): void
    {
        $incidencia = $this->incidencia($this->paquete(), ['fotos' => [UploadedFile::fake()->image('caja.jpg', 400, 300)]]);

        $this->get(route('filament.admin.incidencia.foto', ['incidencia' => $incidencia->id, 'foto' => 1]))->assertRedirect();
    }

    public function test_una_foto_solo_se_lee_de_su_carpeta(): void
    {
        $incidencia = $this->incidencia($this->paquete());
        $otra = $this->incidencia($this->paquete(), ['fotos' => [UploadedFile::fake()->image('caja.jpg', 400, 300)]]);
        Storage::disk('local')->put('cobro/qr.png', 'el QR');

        foreach ([$otra->fotos[0], 'cobro/qr.png', 'incidencias/' . $incidencia->id . '/../../cobro/qr.png'] as $ruta) {
            $incidencia->forceFill(['fotos' => [$ruta]])->save();

            $this->assertNull(Incidencias::rutaFoto($incidencia, 1), $ruta);
            $this->actingAs($this->admin)->get(route('filament.admin.incidencia.foto', ['incidencia' => $incidencia->id, 'foto' => 1]))->assertNotFound();
        }
    }

    public function test_el_detalle_del_paquete_muestra_sus_incidencias(): void
    {
        $paquete = $this->paquete();
        $sinNada = $this->paquete(['destinatario_telefono' => '+59170000002']);
        $incidencia = $this->incidencia($paquete, [
            'tipo' => 'faltante',
            'aviso' => 'remitente',
            'descripcion' => 'Faltaba una de las dos poleras',
            'fotos' => [UploadedFile::fake()->image('caja.jpg', 400, 300)],
        ]);

        $this->actingAs($this->caja);

        Livewire::test(ListPackages::class)
            ->mountTableAction('view', $paquete)
            ->assertSee('Le falta algo o llegó abierto')
            ->assertSee('Faltaba una de las dos poleras')
            ->assertSee('Avisó el remitente')
            ->assertSee('18 de noviembre a las 15:30, por Ana Caja')
            ->assertSee(Incidencias::urlsFotos($incidencia)[0]);

        Livewire::test(ListPackages::class)
            ->mountTableAction('view', $sinNada)
            ->assertDontSee('Le falta algo o llegó abierto');
    }

    public function test_si_se_borra_el_paquete_la_incidencia_queda(): void
    {
        $paquete = $this->paquete();
        $codigo = $paquete->codigo;
        $incidencia = $this->incidencia($paquete);

        $paquete->delete();

        $incidencia->refresh();
        $this->assertNull($incidencia->package_id);
        $this->assertSame($codigo, $incidencia->codigo);

        $this->actingAs($this->admin);

        Livewire::test(ListIncidencias::class)
            ->assertCanSeeTableRecords([$incidencia])
            ->assertSee($codigo)
            ->assertTableColumnHasDescription('codigo', 'El paquete se borró', $incidencia)
            ->assertTableActionHidden('ver_paquete', $incidencia);
    }

    public function test_ver_el_paquete_lleva_a_paquetes_buscando_su_codigo(): void
    {
        $paquete = $this->paquete();
        $incidencia = $this->incidencia($paquete);

        $this->actingAs($this->caja);

        Livewire::test(ListIncidencias::class)
            ->assertTableActionHasUrl('ver_paquete', \App\Filament\Resources\PackageResource::getUrl('index', ['tableSearch' => $paquete->codigo]), $incidencia);
    }
}
