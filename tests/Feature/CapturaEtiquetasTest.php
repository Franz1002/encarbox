<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Models\Captura;
use App\Models\CapturaConexion;
use App\Models\Package;
use App\Models\User;
use App\Services\CapturaEtiquetas;
use App\Services\LecturaEtiquetas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PedidoHttp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Registrar con la cámara del celular (2 de diciembre, a pedido de Franz): en Registrar paquete, «Capturar con el
 * celular» muestra un QR; el celular que lo escanea fotografía cada etiqueta, OCR.space (gratis) la lee y el paquete
 * aparece en la lista de la PC con «Varios» en qué es. La foto se ve al lado para corregir, y se borra al registrar.
 */
class CapturaEtiquetasTest extends TestCase
{
    use RefreshDatabase;

    /** Lo que devuelve OCR.space con una etiqueta de Encarbox llenada a mano. */
    private const LEIDO = "ENCARBOX encarbox.org\t\r\nPara Maria Fernandez\t\r\nCelular 70012345\t\r\n";

    private User $pc;

    private User $celular;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['services.ocrspace.key' => 'clave-de-prueba']);
        $this->pc = $this->usuario('cajero');
        $this->celular = $this->usuario('admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ocrLee(string $texto = self::LEIDO): void
    {
        Http::fake(['api.ocr.space/*' => Http::response([
            'ParsedResults' => [['ParsedText' => $texto, 'FileParseExitCode' => 1]],
            'OCRExitCode' => 1,
            'IsErroredOnProcessing' => false,
        ])]);
    }

    /** La página de Registrar en la PC, con el celular ya conectado (el QR abierto). */
    private function registroConCelular(): Testable
    {
        $this->actingAs($this->pc);

        return Livewire::test(CreatePackage::class)->mountAction('capturarConCelular');
    }

    private function token(Testable $pagina): string
    {
        return (string) $pagina->get('capturaToken');
    }

    /** El celular manda una foto. */
    private function mandarFoto(string $token, ?User $quien = null)
    {
        $this->actingAs($quien ?? $this->celular);

        return $this->post(route('filament.admin.registro.camara.subir', ['token' => $token]), [
            'foto' => UploadedFile::fake()->image('etiqueta.jpg', 1200, 900),
        ], ['Accept' => 'application/json']);
    }

    /** Lo que se registra con cada paquete de la lista que no viene de la foto. */
    private function completar(Testable $pagina): Testable
    {
        $this->actingAs($this->pc);
        $pagina->set('data.remitente_nombre', 'Tienda Sol')->set('data.remitente_telefono', '70000099');

        foreach (array_keys($pagina->get('data.paquetes')) as $clave) {
            $pagina->set("data.paquetes.{$clave}.ubicacion", 'B4');
        }

        return $pagina;
    }

    public function test_el_qr_abre_la_camara_en_el_celular(): void
    {
        $pagina = $this->registroConCelular()->assertSee('Ayudar a registrar');
        $token = $this->token($pagina);

        $this->assertSame(40, strlen($token));
        $this->assertSame($this->pc->id, CapturaConexion::query()->sole()->user_id);

        // Abrirlo otra vez es el mismo QR
        $pagina->mountAction('capturarConCelular');
        $this->assertSame($token, $this->token($pagina));
        $this->assertSame(1, CapturaConexion::query()->count());

        $this->actingAs($this->celular);
        $this->get(route('filament.admin.registro.camara', ['token' => $token]))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Registrar con el celular')
            ->assertSee('Para el registro de')
            ->assertSee('js/captura-celular.js');

        // Entrar con el celular ya se ve en la PC
        $this->actingAs($this->pc);
        $this->getJson(route('filament.admin.registro.camara.pc', ['token' => $token]))->assertJson(['celular' => true, 'fotos' => 0]);
    }

    public function test_sin_sesion_pide_entrar_y_el_repartidor_no_captura(): void
    {
        $token = $this->token($this->registroConCelular());

        auth()->logout();
        $this->get(route('filament.admin.registro.camara', ['token' => $token]))->assertRedirect();

        $this->actingAs($this->usuario('repartidor'));
        $this->get(route('filament.admin.registro.camara', ['token' => $token]))->assertForbidden();
        $this->post(route('filament.admin.registro.camara.subir', ['token' => $token]), [
            'foto' => UploadedFile::fake()->image('etiqueta.jpg'),
        ], ['Accept' => 'application/json'])->assertForbidden();
        $this->get(route('filament.admin.registro.camara.foto', ['captura' => 1]))->assertForbidden();
    }

    public function test_un_qr_que_ya_no_sirve(): void
    {
        $token = $this->token($this->registroConCelular());

        Carbon::setTestNow(now()->addHours(CapturaEtiquetas::HORAS_CONEXION)->addMinute());

        $this->actingAs($this->celular);
        $this->get(route('filament.admin.registro.camara', ['token' => $token]))->assertOk()->assertSee('Este registro ya terminó');
        $this->mandarFoto($token)->assertStatus(410)->assertJson(['cerrada' => true]);

        $this->get(route('filament.admin.registro.camara', ['token' => str_repeat('a', 40)]))->assertSee('Este registro ya terminó');
    }

    public function test_una_foto_se_lee_y_llega_a_la_lista_de_la_pc_y_al_registrar_se_borra(): void
    {
        $this->ocrLee();
        $pagina = $this->registroConCelular();
        $token = $this->token($pagina);

        $this->mandarFoto($token)
            ->assertOk()
            ->assertJson(['ok' => true, 'captura' => ['estado' => 'leida', 'nombre' => 'Maria Fernandez', 'celular' => '70012345', 'dudas' => []]]);

        // A OCR.space, con la clave en su encabezado y el motor que lee la letra a mano
        Http::assertSent(function (PedidoHttp $pedido): bool {
            $partes = collect($pedido->data())->keyBy('name');

            return str_starts_with($pedido->url(), LecturaEtiquetas::URL)
                && $pedido->header('apikey') === ['clave-de-prueba']
                && ($partes['OCREngine']['contents'] ?? null) === '3'
                && ($partes['language']['contents'] ?? null) === 'spa'
                && isset($partes['file']);
        });

        $captura = Captura::query()->sole();
        Storage::disk('local')->assertExists($captura->foto);
        $this->assertStringStartsWith('capturas/', $captura->foto);

        // La PC lo ve al preguntar y lo trae a su lista: el paquete vacío de siempre se va
        $this->actingAs($this->pc);
        $this->getJson(route('filament.admin.registro.camara.pc', ['token' => $token]))->assertJson(['nuevas' => 1, 'fotos' => 1, 'celular' => true]);
        $pagina->call('traerCapturas');

        $paquetes = array_values($pagina->get('data.paquetes'));
        $this->assertCount(1, $paquetes);
        $this->assertSame(['Maria Fernandez', '70012345', 'Varios', $captura->id], [
            $paquetes[0]['destinatario_nombre'], $paquetes[0]['destinatario_telefono'], $paquetes[0]['descripcion'], $paquetes[0]['captura_id'],
        ]);
        $this->assertEquals(config('encarbox.costo_por_defecto'), $paquetes[0]['costo_almacenaje']);
        $pagina->assertSee(route('filament.admin.registro.camara.foto', ['captura' => $captura->id]), false);
        $this->getJson(route('filament.admin.registro.camara.pc', ['token' => $token]))->assertJson(['nuevas' => 0]);

        // Traerlas otra vez no las repite
        $pagina->call('traerCapturas');
        $this->assertCount(1, $pagina->get('data.paquetes'));

        // La foto se ve en la PC, sin que el navegador la guarde
        $this->get(route('filament.admin.registro.camara.foto', ['captura' => $captura->id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');

        $this->completar($pagina)->call('create')->assertHasNoFormErrors();

        $paquete = Package::query()->sole();
        $this->assertSame(['Maria Fernandez', '+59170012345', 'Varios'], [$paquete->destinatario_nombre, $paquete->destinatario_telefono, $paquete->descripcion]);

        // La foto se borró; la captura quedó unida a su paquete y el celular se soltó
        $captura->refresh();
        $this->assertSame($paquete->id, $captura->package_id);
        $this->assertNotNull($captura->usada_at);
        $this->assertNull($captura->foto);
        Storage::disk('local')->assertDirectoryEmpty('capturas/' . $captura->conexion_id);
        $this->assertNotNull(CapturaConexion::query()->sole()->cerrada_at);
        $this->get(route('filament.admin.registro.camara.foto', ['captura' => $captura->id]))->assertNotFound();
    }

    public function test_lo_que_no_se_lee_llega_igual_para_escribirlo_mirando_la_foto(): void
    {
        config(['services.ocrspace.key' => null]);
        Http::fake();
        $pagina = $this->registroConCelular();

        $this->mandarFoto($this->token($pagina))
            ->assertOk()
            ->assertJson(['captura' => ['estado' => 'sin_leer', 'nombre' => null]])
            ->assertJsonPath('captura.motivo', 'La lectura automática no está activada: escribe los datos mirando la foto.');

        Http::assertNothingSent();

        $this->actingAs($this->pc);
        $pagina->call('traerCapturas');
        $paquete = array_values($pagina->get('data.paquetes'))[0];
        $this->assertNull($paquete['destinatario_nombre']);
        $this->assertSame('Varios', $paquete['descripcion']);
        $pagina->assertSee('Sin leer: escríbelo')->assertSee('La lectura automática no está activada');
    }

    public function test_lo_dudoso_se_marca_para_revisarlo(): void
    {
        // Dos celulares sin pista: el primero, como duda
        $this->ocrLee("Cliente: Rosa Mamani\r\nCel 70012345 o 76543210");
        $pagina = $this->registroConCelular();

        $this->mandarFoto($this->token($pagina))->assertJson(['captura' => ['estado' => 'leida', 'dudas' => ['celular']]]);

        $this->actingAs($this->pc);
        $pagina->call('traerCapturas')->assertSee('Revisa el celular: no se leía bien.')->assertSee('Revisar');
        $this->assertSame('celular', array_values($pagina->get('data.paquetes'))[0]['captura_dudas']);
    }

    public function test_si_un_motor_falla_prueba_el_otro(): void
    {
        Http::fakeSequence('api.ocr.space/*')
            ->push(['IsErroredOnProcessing' => true, 'OCRExitCode' => 3, 'ErrorMessage' => ['Timed out waiting for results']])
            ->push(['ParsedResults' => [['ParsedText' => self::LEIDO]], 'OCRExitCode' => 1, 'IsErroredOnProcessing' => false]);

        $leido = LecturaEtiquetas::leer('foto');

        $this->assertSame(['Maria Fernandez', '+59170012345', 'ocrspace-2'], [$leido['nombre'], $leido['celular'], $leido['modelo']]);
        Http::assertSentCount(2);
    }

    public function test_una_clave_que_no_sirve_no_se_arregla_con_otro_motor(): void
    {
        Http::fake(['api.ocr.space/*' => Http::response(['IsErroredOnProcessing' => true, 'OCRExitCode' => 99, 'ErrorMessage' => ['The API key is invalid']])]);

        $leido = LecturaEtiquetas::leer('foto');

        $this->assertFalse($leido['leida']);
        $this->assertStringContainsString('La clave de la lectura automática no sirve', (string) $leido['motivo']);
        Http::assertSentCount(1);
    }

    public function test_sin_cupo_o_con_una_foto_muy_pesada_dice_por_que(): void
    {
        Http::fake(['api.ocr.space/*' => Http::response('You may only perform this action upto maximum 500 number of times within 86400 seconds', 403)]);

        $this->assertStringContainsString('cupo gratis', (string) LecturaEtiquetas::leer('foto')['motivo']);
        Http::assertSentCount(1);

        // Una foto de más de 1 MB ni se manda (el plan gratis no la acepta)
        $this->assertStringContainsString('muy pesada', (string) LecturaEtiquetas::leer(str_repeat('x', LecturaEtiquetas::BYTES_MAXIMO + 1))['motivo']);
        Http::assertSentCount(1);
    }

    public function test_deshacer_en_el_celular_la_saca_de_la_lista_de_la_pc(): void
    {
        $this->ocrLee();
        $pagina = $this->registroConCelular();
        $token = $this->token($pagina);

        $this->mandarFoto($token);
        $primera = Captura::query()->sole();
        $this->actingAs($this->pc);
        $pagina->call('traerCapturas');
        $this->assertSame($primera->id, array_values($pagina->get('data.paquetes'))[0]['captura_id']);

        $this->actingAs($this->celular);
        $this->postJson(route('filament.admin.registro.camara.deshacer', ['token' => $token, 'captura' => $primera->id]))
            ->assertOk()
            ->assertJson(['captura' => ['estado' => 'deshecha']]);
        Storage::disk('local')->assertMissing((string) $primera->foto);

        // La PC la saca de su lista (queda el paquete vacío de siempre) y lo dice
        $this->actingAs($this->pc);
        $this->getJson(route('filament.admin.registro.camara.pc', ['token' => $token]))->assertJson(['quitar' => 1]);
        $pagina->call('traerCapturas')->assertNotified('Se quitó un paquete de la lista');
        $paquetes = array_values($pagina->get('data.paquetes'));
        $this->assertCount(1, $paquetes);
        $this->assertEmpty($paquetes[0]['captura_id'] ?? null);
        $this->assertSame(Captura::QUITADA, $primera->fresh()->estado);

        // Deshecha antes de que la PC la trajera: nunca llega
        $this->mandarFoto($token);
        $segunda = Captura::query()->latest('id')->first();
        $this->actingAs($this->celular);
        $this->postJson(route('filament.admin.registro.camara.deshacer', ['token' => $token, 'captura' => $segunda->id]))->assertOk();
        $this->actingAs($this->pc);
        $pagina->call('traerCapturas');
        $this->assertEmpty(array_values($pagina->get('data.paquetes'))[0]['captura_id'] ?? null);
    }

    public function test_registrar_y_empezar_otro_recibo_sigue_con_el_celular(): void
    {
        $this->ocrLee();
        $pagina = $this->registroConCelular();
        $token = $this->token($pagina);

        $this->mandarFoto($token);
        $this->actingAs($this->pc);
        $pagina->call('traerCapturas');
        $this->completar($pagina)->call('create', true)->assertHasNoFormErrors();

        $this->assertSame($token, $this->token($pagina));
        $this->assertNull(CapturaConexion::query()->sole()->cerrada_at);

        // La foto que sigue va al recibo nuevo, y la barra cuenta solo las de este recibo
        $this->mandarFoto($token);
        $this->actingAs($this->pc);
        $this->getJson(route('filament.admin.registro.camara.pc', ['token' => $token]))->assertJson(['fotos' => 1, 'nuevas' => 1]);
        $pagina->call('traerCapturas');
        $paquetes = array_values($pagina->get('data.paquetes'));
        $this->assertCount(1, $paquetes);
        $this->assertSame(Captura::query()->latest('id')->first()->id, $paquetes[0]['captura_id']);
    }

    public function test_las_fotos_que_llegan_despues_de_registrar_no_se_pierden(): void
    {
        $this->ocrLee();
        $pagina = $this->registroConCelular();
        $token = $this->token($pagina);

        $this->mandarFoto($token);
        $this->actingAs($this->pc);
        $pagina->call('traerCapturas');

        // Otra foto llega justo antes de registrar: la PC todavía no la trajo
        $this->mandarFoto($token);
        $this->completar($pagina)->call('create')->assertHasNoFormErrors()->assertNotified('Llegó una foto del celular después de registrar');

        $conexion = CapturaConexion::query()->sole();
        $this->assertNull($conexion->cerrada_at);
        $this->assertSame(1, Package::query()->count());

        // Al abrir Registrar otra vez, sigue con el celular y la trae
        $otra = Livewire::test(CreatePackage::class)->assertNotified('El celular sigue conectado a este registro');
        $this->assertSame($token, $this->token($otra));
        $otra->call('traerCapturas');
        $this->assertSame(Captura::query()->latest('id')->first()->id, array_values($otra->get('data.paquetes'))[0]['captura_id']);
    }

    public function test_si_se_recarga_la_pagina_vuelve_lo_que_ya_se_habia_fotografiado(): void
    {
        $this->ocrLee();
        $pagina = $this->registroConCelular();
        $token = $this->token($pagina);
        $this->mandarFoto($token);
        $this->actingAs($this->pc);
        $pagina->call('traerCapturas');

        // Otra pestaña que se abre mientras esta pregunta no se la lleva
        $this->getJson(route('filament.admin.registro.camara.pc', ['token' => $token]));
        $this->assertNull(Livewire::test(CreatePackage::class)->get('capturaToken'));

        // La página se recargó: pasa el rato y la nueva la retoma, con lo que ya estaba en la lista
        Carbon::setTestNow(now()->addSeconds(30));
        $nueva = Livewire::test(CreatePackage::class);
        $this->assertSame($token, $this->token($nueva));
        $nueva->call('traerCapturas');
        $this->assertSame('Maria Fernandez', array_values($nueva->get('data.paquetes'))[0]['destinatario_nombre']);

        // Media hora sin movimiento: ya no se retoma
        Carbon::setTestNow(now()->addMinutes(CapturaEtiquetas::MINUTOS_RETOMAR + 1));
        $this->assertNull(Livewire::test(CreatePackage::class)->get('capturaToken'));
    }

    public function test_terminar_suelta_el_celular(): void
    {
        $this->ocrLee();
        $pagina = $this->registroConCelular();
        $token = $this->token($pagina);
        $this->mandarFoto($token);

        $this->actingAs($this->pc);
        $pagina->call('terminarCaptura')->assertNotified('Listo: el celular ya no manda fotos a este registro');

        // Lo que ya había llegado quedó en la lista
        $this->assertSame('Maria Fernandez', array_values($pagina->get('data.paquetes'))[0]['destinatario_nombre']);
        $this->assertNull($pagina->get('capturaToken'));
        $this->mandarFoto($token)->assertStatus(410);
    }

    public function test_la_pc_de_otro_no_ve_este_registro(): void
    {
        $token = $this->token($this->registroConCelular());

        $this->actingAs($this->usuario('cajero'));
        $this->getJson(route('filament.admin.registro.camara.pc', ['token' => $token]))->assertJson(['cerrada' => true]);
    }

    public function test_el_tope_del_dia_frena_la_lectura_pero_no_la_foto(): void
    {
        config(['encarbox.capturas.lecturas_por_dia' => 1]);
        $this->ocrLee();
        $token = $this->token($this->registroConCelular());

        $this->mandarFoto($token)->assertJson(['captura' => ['estado' => 'leida']]);
        $this->mandarFoto($token)
            ->assertJson(['captura' => ['estado' => 'sin_leer']])
            ->assertJsonPath('captura.motivo', 'Hoy ya se leyeron 1 etiquetas, el tope del día: escribe los datos mirando la foto.');

        Http::assertSentCount(1);
        $this->assertSame(2, Captura::query()->whereNotNull('foto')->count());
    }

    public function test_lo_que_no_es_una_foto_no_entra(): void
    {
        $token = $this->token($this->registroConCelular());
        $this->actingAs($this->celular);

        $this->post(route('filament.admin.registro.camara.subir', ['token' => $token]), [
            'foto' => UploadedFile::fake()->create('lista.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('errors.foto.0', 'Eso no es una foto.');

        $this->assertSame(0, Captura::query()->count());
    }

    public function test_lo_que_no_se_registro_se_borra_al_dia_siguiente(): void
    {
        $this->ocrLee();
        $token = $this->token($this->registroConCelular());
        $this->mandarFoto($token);
        $vieja = Captura::query()->sole();

        // Al otro día (la sesión de ayer ya se habría cerrado: se empieza otra)
        Carbon::setTestNow(now()->addDay()->startOfDay()->addHour());
        $this->flushSession();
        $hoy = $this->token($this->registroConCelular());
        $this->mandarFoto($hoy);

        CapturaEtiquetas::olvidarViejas();

        $this->assertNull(Captura::query()->find($vieja->id));
        Storage::disk('local')->assertMissing((string) $vieja->foto);
        $this->assertSame(1, Captura::query()->count());

        // La conexión de ayer se va cuando ya no le queda ninguna foto y pasaron sus horas
        Carbon::setTestNow(now()->addHours(CapturaEtiquetas::HORAS_CONEXION));
        CapturaEtiquetas::olvidarViejas();
        $this->assertNull(CapturaConexion::query()->where('token', $token)->first());
    }

    public function test_en_la_demo_se_inventa_lo_leido(): void
    {
        config(['encarbox.demo' => true, 'services.ocrspace.key' => null]);
        Http::fake();
        $pagina = $this->registroConCelular();

        $this->mandarFoto($this->token($pagina))->assertJson(['captura' => ['estado' => 'leida']]);
        Http::assertNothingSent();
        $this->assertSame('demo', Captura::query()->sole()->leida_con);
    }

    public function test_el_comando_prueba_la_clave_con_una_etiqueta_de_ejemplo(): void
    {
        config(['services.ocrspace.key' => null]);
        $this->artisan('etiquetas:prueba')->expectsOutputToContain('Falta la clave OCR_SPACE_KEY')->assertFailed();

        config(['services.ocrspace.key' => 'clave-de-prueba']);
        $this->ocrLee("ENCARBOX encarbox.org\r\nPara María Fernández\r\nCelular 7001 2345");
        $this->artisan('etiquetas:prueba')
            ->expectsOutputToContain('La lectura funciona.')
            ->expectsOutputToContain('Leyó: María Fernández · 70012345')
            ->expectsOutputToContain('Leyó bien la etiqueta de ejemplo')
            ->assertSuccessful();

        Http::assertSent(fn (PedidoHttp $pedido): bool => collect($pedido->data())->firstWhere('name', 'file') !== null);
        $this->assertNotNull(\App\Console\Commands\EtiquetasPrueba::etiquetaDeEjemplo());
    }

    public function test_registrar_carga_la_barra_del_celular(): void
    {
        $this->actingAs($this->pc);

        $this->get(\App\Filament\Resources\PackageResource::getUrl('create'))
            ->assertOk()
            ->assertSee('js/registro-camara.js', false)
            ->assertSee('Capturar con celulares');
    }
}
