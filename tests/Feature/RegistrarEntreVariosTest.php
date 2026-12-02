<?php

namespace Tests\Feature;

use App\Filament\Pages\AyudarARegistrar;
use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Models\Captura;
use App\Models\CapturaCelular;
use App\Models\CapturaConexion;
use App\Models\Package;
use App\Models\User;
use App\Services\CapturaEtiquetas;
use App\Support\BarraMovil;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Registrar entre varios (2 de diciembre, a pedido de Franz: «cuando tengo como 50 pedidos de una vendedora y tengo que
 * registrar yo solito me tardo»): dos o tres personas mandan paquetes desde su celular, con una foto o escritos a mano,
 * al mismo registro de la PC. Una sola persona, en la PC, revisa y registra: un solo recibo. Cada celular ve lo suyo y
 * la cuenta de todos, y entra desde «Ayudar a registrar».
 */
class RegistrarEntreVariosTest extends TestCase
{
    use RefreshDatabase;

    private User $pc;

    private User $ana;

    private User $juan;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['services.ocrspace.key' => 'clave-de-prueba']);
        $this->pc = $this->usuario('cajero', ['name' => 'Franz Coca']);
        $this->ana = $this->usuario('admin', ['name' => 'Ana Pérez']);
        $this->juan = $this->usuario('cajero', ['name' => 'Juan Rojas']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ocrLee(): void
    {
        Http::fake(['api.ocr.space/*' => Http::response([
            'ParsedResults' => [['ParsedText' => "Para Maria Fernandez\r\nCelular 70012345\r\n", 'FileParseExitCode' => 1]],
            'OCRExitCode' => 1,
            'IsErroredOnProcessing' => false,
        ])]);
    }

    /** La página de Registrar en la PC, abierta a los celulares («Capturar con celulares»). */
    private function registroAbierto(): Testable
    {
        $this->actingAs($this->pc);

        return Livewire::test(CreatePackage::class)->mountAction('capturarConCelular');
    }

    private function token(Testable $pagina): string
    {
        return (string) $pagina->get('capturaToken');
    }

    private function escribir(string $token, User $quien, array $datos)
    {
        $this->actingAs($quien);

        return $this->postJson(route('filament.admin.registro.camara.escribir', ['token' => $token]), $datos);
    }

    private function foto(string $token, User $quien, array $datos = [])
    {
        $this->actingAs($quien);

        return $this->post(route('filament.admin.registro.camara.subir', ['token' => $token]), $datos + [
            'foto' => UploadedFile::fake()->image('etiqueta.jpg', 1200, 900),
        ], ['Accept' => 'application/json']);
    }

    /**
     * Lo que pregunta la PC cada 2 segundos, contando lo de su formulario: la lista en la dirección y el remitente en un
     * encabezado (como public/js/registro-camara.js).
     */
    private function preguntaLaPc(string $token, array $dePc = [])
    {
        $this->actingAs($this->pc);
        $remitente = $dePc['remitente'] ?? null;
        unset($dePc['remitente']);

        return $this->getJson(
            route('filament.admin.registro.camara.pc', ['token' => $token] + $dePc),
            $remitente !== null ? ['X-Encarbox-Remitente' => rawurlencode($remitente)] : [],
        );
    }

    private function estado(string $token, User $quien)
    {
        $this->actingAs($quien);

        return $this->getJson(route('filament.admin.registro.camara.estado', ['token' => $token]));
    }

    public function test_dos_celulares_mandan_al_mismo_registro_y_sale_un_solo_recibo(): void
    {
        $this->ocrLee();
        $pagina = $this->registroAbierto();
        $token = $this->token($pagina);

        // Ana con una foto, eligiendo el tamaño; Juan escribe uno a mano
        $this->foto($token, $this->ana, ['tarifa' => '5'])->assertOk()->assertJson(['ok' => true, 'captura' => ['detalle' => 'Bs 5']]);
        $this->escribir($token, $this->juan, [
            'nombre' => 'CARLOS DE LA CRUZ',
            'celular' => '7001 2399',
            'descripcion' => 'zapatos;cartera',
            'tarifa' => '7',
        ])
            ->assertOk()
            ->assertJson(['ok' => true, 'captura' => [
                'estado' => 'leida',
                'a_mano' => true,
                'nombre' => 'Carlos de la Cruz',
                'celular' => '70012399',
                'detalle' => 'Zapatos; Cartera · Bs 7',
                'foto' => null,
            ]]);

        $escrito = Captura::query()->where('a_mano', true)->sole();
        $this->assertNull($escrito->foto);
        $this->assertNull($escrito->leida_con);
        $this->assertSame('+59170012399', $escrito->celular);

        // La PC ve a los dos, con lo que mandó cada uno
        $this->preguntaLaPc($token)
            ->assertOk()
            ->assertJson(['celular' => true, 'nuevas' => 2, 'fotos' => 2])
            ->assertJsonCount(2, 'celulares')
            ->assertJsonFragment(['nombre' => 'Ana', 'conectado' => true, 'cuantos' => 1])
            ->assertJsonFragment(['nombre' => 'Juan', 'conectado' => true, 'cuantos' => 1]);

        // Los trae a su lista, cada uno con quién lo mandó, qué es y su tamaño
        $pagina->call('traerCapturas');
        $paquetes = collect($pagina->get('data.paquetes'))->values();
        $this->assertCount(2, $paquetes);

        $deAna = $paquetes->firstWhere('captura_de', 'Ana');
        $deJuan = $paquetes->firstWhere('captura_de', 'Juan');
        $this->assertSame(['Maria Fernandez', 'Varios', '5', null], [$deAna['destinatario_nombre'], $deAna['descripcion'], (string) $deAna['costo_almacenaje'], $deAna['captura_mano'] ?? null]);
        $this->assertSame(['Carlos de la Cruz', '70012399', 'Zapatos; Cartera', '7', '1'], [
            $deJuan['destinatario_nombre'], $deJuan['destinatario_telefono'], $deJuan['descripcion'], (string) $deJuan['costo_almacenaje'], $deJuan['captura_mano'],
        ]);
        $pagina->assertSee('Lo escribió Juan en su celular.')->assertSee('De la foto de Ana.');

        // La PC registra todo junto: un recibo, con lo que eligió cada celular
        $pagina->set('data.remitente_nombre', 'Tienda Sol')->set('data.remitente_telefono', '70000099');
        foreach (array_keys($pagina->get('data.paquetes')) as $clave) {
            $pagina->set("data.paquetes.{$clave}.ubicacion", 'B4');
        }
        $pagina->call('create')->assertHasNoFormErrors();

        $registrados = Package::query()->orderBy('id')->get();
        $this->assertCount(2, $registrados);
        $this->assertCount(1, $registrados->pluck('lote')->unique());
        $carlos = $registrados->firstWhere('destinatario_nombre', 'Carlos de la Cruz');
        $this->assertSame('Zapatos; Cartera', $carlos->descripcion);
        $this->assertEquals(7, $carlos->costo_almacenaje);
        $this->assertEquals(5, $registrados->firstWhere('destinatario_nombre', 'Maria Fernandez')->costo_almacenaje);

        // Las dos quedaron unidas a su paquete; la foto se borró y el registro se cerró
        $this->assertSame(0, Captura::query()->whereNull('package_id')->count());
        $this->assertSame(0, Captura::query()->whereNotNull('foto')->count());
        $this->assertNotNull(CapturaConexion::query()->sole()->cerrada_at);
        $this->escribir($token, $this->juan, ['nombre' => 'Otro', 'celular' => '70012300'])->assertStatus(410)->assertJson(['cerrada' => true]);
    }

    public function test_lo_escrito_a_mano_se_revisa(): void
    {
        $token = $this->token($this->registroAbierto());

        $this->escribir($token, $this->juan, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['nombre' => 'Escribe el nombre del destinatario.', 'celular' => 'Escribe el celular del destinatario.']);

        $this->escribir($token, $this->juan, ['nombre' => 'Ana', 'celular' => '12345678'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['celular' => 'Ese celular no existe.']);

        // El tamaño tiene que ser uno de la lista (Bs 3, 5 o 7)
        $this->escribir($token, $this->juan, ['nombre' => 'Ana', 'celular' => '70012345', 'tarifa' => '4'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tarifa' => 'Elige uno de los tamaños.']);

        // Un celular de otro país, con su código
        $this->escribir($token, $this->juan, ['nombre' => 'Ana', 'celular' => '+54 9 11 2345-6789'])->assertOk();
        $this->assertSame('+5491123456789', Captura::query()->sole()->celular);

        // Sin qué es, va «Varios»; sin tamaño, la PC le pone el del paquete anterior
        $this->assertNull(Captura::query()->sole()->descripcion);
        $this->assertSame('Varios', CapturaEtiquetas::paraLaLista(Captura::query()->sole())['descripcion']);
        $this->assertArrayNotHasKey('costo_almacenaje', CapturaEtiquetas::paraLaLista(Captura::query()->sole()));
    }

    public function test_el_repartidor_no_manda_paquetes(): void
    {
        $token = $this->token($this->registroAbierto());

        $this->escribir($token, $this->usuario('repartidor'), ['nombre' => 'Ana', 'celular' => '70012345'])->assertForbidden();
        $this->estado($token, $this->usuario('repartidor'))->assertForbidden();
        $this->assertSame(0, Captura::query()->count());
    }

    public function test_cada_celular_ve_lo_suyo_y_la_cuenta_de_todos(): void
    {
        $token = $this->token($this->registroAbierto());

        $this->escribir($token, $this->ana, ['nombre' => 'Uno', 'celular' => '70012301'])->assertOk();
        $this->escribir($token, $this->ana, ['nombre' => 'Dos', 'celular' => '70012302'])->assertOk();
        $this->escribir($token, $this->juan, ['nombre' => 'Tres', 'celular' => '70012303'])->assertOk();

        // La PC cuenta su remitente y su lista: 4 paquetes, 2 escritos en ella (los otros 2 ya los trajo)
        Captura::query()->where('user_id', $this->ana->id)->update(['tomada_at' => now()]);
        // (el remitente va en un encabezado, con sus acentos)
        $this->preguntaLaPc($token, ['remitente' => 'Ñandú Modas', 'lista' => 4, 'en_pc' => 2])->assertOk();

        $conexion = CapturaConexion::query()->sole();
        $this->assertSame(['Ñandú Modas', 4, 2], [$conexion->remitente, $conexion->en_lista, $conexion->en_pc]);

        // Juan ve: el remitente, 5 en total (4 de la lista y el suyo, que la PC todavía no trajo), y quién mandó cuánto
        $this->estado($token, $this->juan)
            ->assertOk()
            ->assertJson([
                'cerrada' => false,
                'pc' => 'Franz',
                'pc_mirando' => true,
                'remitente' => 'Ñandú Modas',
                'total' => 5,
                'personas' => [
                    ['nombre' => 'Juan', 'cuantos' => 1, 'tu' => true],
                    ['nombre' => 'Ana', 'cuantos' => 2, 'tu' => false],
                    ['nombre' => 'Franz', 'cuantos' => 2, 'tu' => false],
                ],
            ])
            // Lo suyo, para volver a mostrarlo si recarga la página
            ->assertJsonCount(1, 'mias')
            ->assertJsonPath('mias.0.nombre', 'Tres');

        // Preguntar deja anotado que sigue ahí
        $this->assertTrue(CapturaCelular::query()->where('user_id', $this->juan->id)->exists());

        // Lo deshecho no cuenta
        $this->actingAs($this->ana);
        $this->postJson(route('filament.admin.registro.camara.deshacer', ['token' => $token, 'captura' => Captura::query()->where('nombre', 'Uno')->value('id')]))->assertOk();
        $this->estado($token, $this->ana)->assertJsonFragment(['nombre' => 'Ana', 'cuantos' => 1, 'tu' => true]);

        // Sin la PC mirando, el celular lo sabe; terminado, se lo dice
        Carbon::setTestNow(now()->addMinutes(2));
        $this->flushSession();
        $this->estado($token, $this->juan)->assertJson(['pc_mirando' => false]);
        CapturaEtiquetas::cerrar(CapturaConexion::query()->sole());
        $this->estado($token, $this->juan)->assertOk()->assertJson(['cerrada' => true]);
    }

    public function test_ayudar_a_registrar_muestra_los_registros_abiertos(): void
    {
        // Sin nada abierto: lo dice, y la barra del celular no ofrece «Ayudar»
        $this->actingAs($this->ana);
        $this->get(AyudarARegistrar::getUrl())->assertOk()->assertSee('Ahora nadie está registrando con celulares.');
        $this->assertNotContains('Ayudar', array_column(BarraMovil::botones(), 'etiqueta'));

        $pagina = $this->registroAbierto();
        $token = $this->token($pagina);
        $this->preguntaLaPc($token, ['remitente' => 'Tienda Sol', 'lista' => 3, 'en_pc' => 3]);

        // Ana lo ve, con un toque entra a la cámara de ese registro; en la barra y en el menú, cuántos esperan ayuda
        $this->actingAs($this->ana);
        $this->get(AyudarARegistrar::getUrl())
            ->assertOk()
            ->assertSee('Registro de Franz · Tienda Sol')
            ->assertSee('3 paquetes')
            ->assertSee(CapturaEtiquetas::url(CapturaConexion::query()->sole()), false)
            ->assertSee('Ayudar');
        $this->assertSame('1', AyudarARegistrar::getNavigationBadge());
        $ayudar = collect(BarraMovil::botones())->firstWhere('etiqueta', 'Ayudar');
        $this->assertSame('1', $ayudar['insignia']);
        $this->assertSame(AyudarARegistrar::getUrl(), $ayudar['url']);

        // Entra: la cámara de ese registro, y la PC lo ve conectado
        $this->get(CapturaEtiquetas::url(CapturaConexion::query()->sole()))->assertOk()->assertSee('Para el registro de Franz en la PC')->assertSee('Escribir');
        $this->preguntaLaPc($token)->assertJsonFragment(['nombre' => 'Ana', 'conectado' => true, 'cuantos' => 0]);

        // Quien lo abrió lo ve como suyo, sin número en el menú
        $this->actingAs($this->pc);
        $this->get(AyudarARegistrar::getUrl())->assertSee('Tu registro en la PC')->assertSee('Entrar');
        $this->assertNull(AyudarARegistrar::getNavigationBadge());

        // Con la PC sin mirar (se cerró la pestaña), ya no se ofrece
        Carbon::setTestNow(now()->addSeconds(CapturaEtiquetas::SEGUNDOS_AYUDAR + 5));
        $this->flushSession();
        $this->actingAs($this->ana);
        $this->get(AyudarARegistrar::getUrl())->assertOk()->assertSee('Ahora nadie está registrando con celulares.');
        $this->assertNull(AyudarARegistrar::getNavigationBadge());

        // El repartidor no registra: ni la página ni el botón
        $repartidor = $this->usuario('repartidor');
        $this->actingAs($repartidor);
        $this->get(AyudarARegistrar::getUrl())->assertForbidden();
    }

    public function test_la_barra_de_la_pc_cuenta_lo_que_trae_de_cada_celular(): void
    {
        $pagina = $this->registroAbierto();
        $token = $this->token($pagina);

        $this->escribir($token, $this->ana, ['nombre' => 'Uno', 'celular' => '70012301']);
        $this->escribir($token, $this->ana, ['nombre' => 'Dos', 'celular' => '70012302']);
        $this->estado($token, $this->juan);

        // Los que más mandaron primero; quien solo entró, con cero
        $this->preguntaLaPc($token)
            ->assertJsonPath('celulares.0.nombre', 'Ana')
            ->assertJsonPath('celulares.0.cuantos', 2)
            ->assertJsonPath('celulares.1.nombre', 'Juan')
            ->assertJsonPath('celulares.1.cuantos', 0);

        // Un celular que no da señales hace rato ya no figura conectado, pero lo que mandó sigue contando
        Carbon::setTestNow(now()->addSeconds(CapturaEtiquetas::SEGUNDOS_CELULAR + 5));
        $this->flushSession();
        $this->preguntaLaPc($token)
            ->assertJson(['celular' => false])
            ->assertJsonPath('celulares.0.conectado', false)
            ->assertJsonPath('celulares.0.cuantos', 2);
    }
}
