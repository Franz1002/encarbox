<?php

namespace Tests\Feature;

use App\Filament\Pages\Conversaciones as Pagina;
use App\Jobs\MarcarLeidoWhatsapp;
use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\ArchivosWhatsapp;
use App\Services\WhatsApp\Conversaciones;
use App\Services\WhatsApp\PlantillasTexto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Conversaciones como WhatsApp (28 de noviembre, a pedido de Franz): los archivos que llegan se bajan y se ven adentro
 * (90 días, privados), las reacciones van pegadas a su mensaje, la cita, las palomitas, el texto de verdad de las
 * plantillas, la ubicación, el nombre de su WhatsApp, el «leído» para Meta, mandar una foto o un documento y las
 * respuestas rápidas. Meta se simula.
 */
class ConversacionesWhatsappTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETO = 'secreto-de-prueba';

    private const CLIENTE = '59170000001';

    private int $entrantes = 0;

    /** Lo que Meta da al bajar un archivo: [contenido, tipo, peso que dice]. */
    private array $archivoDeMeta = [];

    /** Lo que responde Meta al pedirle el texto de las plantillas (Http::fake no se puede cambiar después). */
    private $plantillasDeMeta = null;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        config([
            'services.whatsapp.token' => 'token-de-prueba',
            'services.whatsapp.phone_number_id' => '100000000000001',
            'services.whatsapp.waba_id' => '300000000000003',
            'services.whatsapp.app_secret' => self::SECRETO,
        ]);

        $this->archivoDeMeta = [$this->png(), 'image/png', 2000];
        $this->fakeMeta();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** Meta de mentira: bajar archivos, subir, enviar y las plantillas con su texto. */
    private function fakeMeta(): void
    {
        $enviados = 0;

        Http::fake(function (Request $request) use (&$enviados) {
            $plantillas = $this->plantillasDeMeta;
            $url = $request->url();

            if (str_contains($url, 'lookaside.fbsbx.com')) {
                return Http::response($this->archivoDeMeta[0], 200, ['Content-Type' => $this->archivoDeMeta[1]]);
            }

            if (str_contains($url, 'message_templates')) {
                return $plantillas ? $plantillas() : Http::response(['data' => []]);
            }

            if (str_ends_with(parse_url($url, PHP_URL_PATH), '/media')) {
                return Http::response(['id' => 'media-subido-1']);
            }

            if (str_ends_with(parse_url($url, PHP_URL_PATH), '/messages')) {
                return Http::response(['messages' => [['id' => 'wamid.salida.' . (++$enviados)]], 'success' => true]);
            }

            // Ubicar un archivo que mandó el cliente
            return Http::response([
                'url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1',
                'mime_type' => $this->archivoDeMeta[1],
                'file_size' => $this->archivoDeMeta[2],
            ]);
        });
    }

    private function png(): string
    {
        $imagen = imagecreatetruecolor(20, 20);
        imagefill($imagen, 0, 0, imagecolorallocate($imagen, 200, 30, 30));
        ob_start();
        imagepng($imagen);

        return (string) ob_get_clean();
    }

    /** Lo que Meta manda al webhook, firmado, con el nombre de su WhatsApp. */
    private function llega(array $mensaje, ?string $perfil = 'Mari 🌸'): TestResponse
    {
        $mensaje += ['from' => self::CLIENTE, 'id' => 'wamid.entrada.' . (++$this->entrantes), 'timestamp' => (string) time()];

        $valor = ['messaging_product' => 'whatsapp', 'messages' => [$mensaje]];

        if ($perfil !== null) {
            $valor['contacts'] = [['wa_id' => self::CLIENTE, 'profile' => ['name' => $perfil]]];
        }

        $cuerpo = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => $valor]]]]]);

        return $this->call('POST', '/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $cuerpo, self::SECRETO),
        ], $cuerpo);
    }

    private function saliente(array $datos = []): WhatsappMensaje
    {
        return WhatsappMensaje::create($datos + [
            'direccion' => 'saliente',
            'telefono' => self::CLIENTE,
            'tipo' => 'text',
            'contenido' => 'Hola, le escribimos de Encarbox.',
            'wamid' => 'wamid.nuestro.' . \Illuminate\Support\Str::random(12),
            'estado' => 'sent',
        ]);
    }

    private function hilo(): array
    {
        return Conversaciones::hilo(self::CLIENTE)->keyBy('id')->all();
    }

    // ── Lo que llega ─────────────────────────────────────────

    public function test_una_foto_que_llega_se_baja_y_se_ve_en_la_conversacion_con_su_texto_y_el_nombre_de_su_whatsapp(): void
    {
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-foto-1', 'mime_type' => 'image/jpeg', 'caption' => 'Así llegó la caja']])->assertOk();

        $m = WhatsappMensaje::where('direccion', 'entrante')->sole();
        $this->assertSame('Así llegó la caja', $m->contenido);
        $this->assertSame('Mari 🌸', $m->perfil);
        $this->assertNotNull($m->media_ruta);
        $this->assertStringStartsWith('whatsapp/', $m->media_ruta);
        Storage::disk('local')->assertExists($m->media_ruta);
        $this->assertSame('image/png', $m->media_mime);

        $globo = $this->hilo()[$m->id];
        $this->assertSame('imagen', $globo['vista']);
        $this->assertSame('listo', $globo['archivo']['estado']);
        $this->assertTrue($globo['archivo']['se_muestra']);
        $this->assertSame('Así llegó la caja', $globo['texto']);

        // En la lista, el nombre de su WhatsApp (no tiene paquetes)
        $fila = Conversaciones::lista()->firstWhere('telefono', self::CLIENTE);
        $this->assertSame('Mari 🌸', $fila['perfil']);

        // En una línea (la lista, una cita): «📷» con lo que escribió
        $this->llega(['type' => 'text', 'text' => ['body' => 'Esa es'], 'context' => ['id' => $m->wamid]]);
        $this->assertSame('📷 Así llegó la caja', collect($this->hilo())->firstWhere('texto', 'Esa es')['cita']['texto']);

        // Se busca también por el nombre de su WhatsApp
        $this->assertCount(1, Conversaciones::lista('Mari'));
    }

    public function test_el_archivo_lo_ven_solo_quienes_ven_conversaciones_y_lo_que_no_es_seguro_se_descarga(): void
    {
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-foto-1', 'mime_type' => 'image/png']]);
        $foto = WhatsappMensaje::where('tipo', 'image')->sole();

        $this->actingAs($this->usuario('cajero'))
            ->get(route('filament.admin.whatsapp.archivo', $foto->id))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->actingAs($this->usuario('repartidor'))
            ->get(route('filament.admin.whatsapp.archivo', $foto->id))
            ->assertForbidden();

        // Un archivo que el navegador podría correr (un SVG con un guion adentro): nunca se abre en la página
        $this->archivoDeMeta = ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'image/svg+xml', 100];
        $this->llega(['type' => 'document', 'document' => ['id' => 'media-doc-1', 'mime_type' => 'image/svg+xml', 'filename' => 'factura.svg']]);
        $doc = WhatsappMensaje::where('tipo', 'document')->sole();

        $respuesta = $this->actingAs($this->usuario('admin'))->get(route('filament.admin.whatsapp.archivo', $doc->id));
        $respuesta->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertStringStartsWith('attachment', (string) $respuesta->headers->get('Content-Disposition'));
        $this->assertSame('documento', $this->hilo()[$doc->id]['vista']);
        $this->assertFalse($this->hilo()[$doc->id]['archivo']['se_muestra']);
    }

    public function test_un_archivo_muy_grande_no_se_baja_y_la_conversacion_lo_dice(): void
    {
        $this->archivoDeMeta = ['x', 'video/mp4', 40 * 1024 * 1024];

        $this->llega(['type' => 'video', 'video' => ['id' => 'media-video-1', 'mime_type' => 'video/mp4']])->assertOk();

        $m = WhatsappMensaje::where('tipo', 'video')->sole();
        $this->assertNull($m->media_ruta);
        $this->assertSame('muy_grande', $m->error);
        $this->assertSame('muy_grande', $this->hilo()[$m->id]['archivo']['estado']);
    }

    public function test_un_audio_y_un_comprobante_igual_quedan_para_verlos(): void
    {
        $this->archivoDeMeta = ['OggS-audio', 'audio/ogg', 500];
        $this->llega(['type' => 'audio', 'audio' => ['id' => 'media-audio-1', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true]]);

        $m = WhatsappMensaje::where('tipo', 'audio')->sole();
        $globo = $this->hilo()[$m->id];
        $this->assertSame('audio', $globo['vista']);
        $this->assertSame('audio', $globo['archivo']['es']);
        $this->assertTrue($globo['archivo']['nota_voz']);
        $this->assertSame('audio/ogg', $m->media_mime);
    }

    public function test_la_reaccion_va_pegada_a_su_mensaje_y_la_cita_dice_a_cual_responde(): void
    {
        $nuestro = $this->saliente(['wamid' => 'wamid.nuestro.1', 'contenido' => 'Su paquete ya salió con el repartidor.']);

        $this->llega(['type' => 'reaction', 'reaction' => ['message_id' => 'wamid.nuestro.1', 'emoji' => '👍']]);
        $this->llega(['type' => 'text', 'text' => ['body' => '¿A qué hora llega?'], 'context' => ['from' => '59162208746', 'id' => 'wamid.nuestro.1']]);

        $hilo = $this->hilo();
        $this->assertSame('👍', $hilo[$nuestro->id]['reaccion']);
        // La reacción no es un globo aparte
        $this->assertCount(0, collect($hilo)->where('vista', 'reaccion'));

        $pregunta = collect($hilo)->firstWhere('texto', '¿A qué hora llega?');
        $this->assertSame(['de' => 'Encarbox', 'texto' => 'Su paquete ya salió con el repartidor.'], $pregunta['cita']);

        // Quitar la reacción (Meta la manda vacía) la saca del mensaje
        $this->llega(['type' => 'reaction', 'reaction' => ['message_id' => 'wamid.nuestro.1', 'emoji' => '']]);
        $this->assertNull($this->hilo()[$nuestro->id]['reaccion']);

        // Una reacción a un mensaje que ya no está en la conversación se ve suelta y no va a la campana
        $this->llega(['type' => 'reaction', 'reaction' => ['message_id' => 'wamid.que.no.esta', 'emoji' => '❤️']]);
        $suelta = collect($this->hilo())->firstWhere('vista', 'reaccion');
        $this->assertSame('Reaccionó ❤️ a un mensaje anterior', $suelta['texto']);
    }

    public function test_las_palomitas_dicen_enviado_entregado_y_leido(): void
    {
        $enviado = $this->saliente(['estado' => 'sent']);
        $entregado = $this->saliente(['estado' => 'delivered']);
        $leido = $this->saliente(['estado' => 'read']);
        $fallo = $this->saliente(['estado' => 'failed', 'error' => 'Message failed to send because more than 24 hours have passed']);

        $hilo = $this->hilo();
        $this->assertSame('enviado', $hilo[$enviado->id]['palomitas']);
        $this->assertSame('entregado', $hilo[$entregado->id]['palomitas']);
        $this->assertSame('leido', $hilo[$leido->id]['palomitas']);
        $this->assertNull($hilo[$fallo->id]['palomitas']);
        $this->assertNotNull($hilo[$fallo->id]['fallo']);
    }

    public function test_la_ubicacion_y_el_contacto_se_ven_con_lo_que_mandaron(): void
    {
        $this->llega(['type' => 'location', 'location' => ['latitude' => -17.39, 'longitude' => -66.157, 'name' => 'Mercado Calatayud', 'address' => 'Av. Aroma']]);
        $this->llega(['type' => 'contacts', 'contacts' => [['name' => ['formatted_name' => 'Juan Pérez'], 'phones' => [['phone' => '+591 7000 0002']]]]]);

        $hilo = collect($this->hilo());
        $ubicacion = $hilo->firstWhere('vista', 'ubicacion')['ubicacion'];
        $this->assertSame('Mercado Calatayud', $ubicacion['nombre']);
        $this->assertSame('https://www.google.com/maps/search/?api=1&query=-17.39,-66.157', $ubicacion['enlace']);

        $contacto = $hilo->firstWhere('vista', 'contacto')['contactos'][0];
        $this->assertSame(['nombre' => 'Juan Pérez', 'telefonos' => ['+591 7000 0002']], $contacto);
    }

    // ── Las plantillas ─────────────────────────────────────────

    private function avisoEnviado(): WhatsappMensaje
    {
        $paquete = $this->paquete();

        return $this->saliente([
            'package_id' => $paquete->id,
            'tipo' => 'template',
            'plantilla' => 'aviso_paquete_con_pdf',
            'contenido' => null,
            'payload' => ['type' => 'template', 'template' => ['name' => 'aviso_paquete_con_pdf', 'language' => ['code' => 'es'], 'components' => [
                ['type' => 'header', 'parameters' => [['type' => 'document', 'document' => ['id' => 'm1', 'filename' => 'Encarbox-ENB-K3A7UV.pdf']]]],
                ['type' => 'body', 'parameters' => [
                    ['type' => 'text', 'parameter_name' => 'nombre_destinatario', 'text' => 'María'],
                    ['type' => 'text', 'parameter_name' => 'numero_paquete', 'text' => 'ENB-K3A7UV'],
                ]],
            ]]],
        ]);
    }

    public function test_la_plantilla_se_ve_con_su_texto_de_verdad_su_pdf_y_sus_botones(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true]);
        $this->plantillasDeMeta = (fn () => Http::response(['data' => [[
            'name' => 'aviso_paquete_con_pdf',
            'language' => 'es',
            'status' => 'APPROVED',
            'components' => [
                ['type' => 'HEADER', 'format' => 'DOCUMENT'],
                ['type' => 'BODY', 'text' => 'Hola, {{nombre_destinatario}}. Tiene un paquete en Encarbox: {{numero_paquete}}.'],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Retiro en oficina'], ['type' => 'QUICK_REPLY', 'text' => 'Quiero domicilio']]],
            ],
        ]]]));
        $aviso = $this->avisoEnviado();

        $globo = $this->hilo()[$aviso->id];
        $this->assertSame('plantilla', $globo['vista']);
        $this->assertSame('Hola, María. Tiene un paquete en Encarbox: ENB-K3A7UV.', $globo['texto']);
        $this->assertSame(['Retiro en oficina', 'Quiero domicilio'], $globo['botones']);
        $this->assertSame('Encarbox-ENB-K3A7UV.pdf', $globo['pdf']['nombre']);
        $this->assertSame(route('ticket.show', $aviso->package_id), $globo['pdf']['url']);

        // Se le pide a Meta una vez: después queda guardado un día
        app()->forgetInstance('whatsapp.plantillas.texto.v1');
        $this->hilo();
        Http::assertSentCount(1);
    }

    public function test_si_meta_no_da_el_texto_de_la_plantilla_queda_el_resumen_y_no_se_vuelve_a_preguntar_enseguida(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true]);
        $this->plantillasDeMeta = fn () => Http::response(['error' => ['message' => 'caída']], 500);
        $aviso = $this->avisoEnviado();

        $globo = $this->hilo()[$aviso->id];
        $this->assertStringStartsWith('Aviso: tiene un paquete en Encarbox', $globo['texto']);
        $this->assertSame('Encarbox-ENB-K3A7UV.pdf', $globo['pdf']['nombre']);

        $pedidos = count(Http::recorded());
        app()->forgetInstance('whatsapp.plantillas.texto.v1');
        $this->hilo();
        $this->assertCount($pedidos, Http::recorded(), 'Volvió a preguntarle a Meta antes de los 10 minutos');

        PlantillasTexto::olvidar();
    }

    // ── Leído en WhatsApp ─────────────────────────────────────────

    public function test_al_abrir_la_conversacion_sus_mensajes_quedan_leidos_en_whatsapp_una_sola_vez(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true]);
        $this->llega(['type' => 'text', 'text' => ['body' => 'Hola'], 'id' => 'wamid.hola']);
        $this->llega(['type' => 'text', 'text' => ['body' => '¿Está mi paquete?'], 'id' => 'wamid.pregunta']);

        Bus::fake([MarcarLeidoWhatsapp::class]);
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(Pagina::class)->call('abrir', self::CLIENTE);
        Bus::assertDispatched(MarcarLeidoWhatsapp::class, fn (MarcarLeidoWhatsapp $job): bool => $job->wamid === 'wamid.pregunta');

        // Abrirla de nuevo, o que se actualice sola, no se lo vuelve a decir a Meta
        Livewire::test(Pagina::class)->call('abrir', self::CLIENTE)->call('refrescar', true);
        Bus::assertDispatchedTimes(MarcarLeidoWhatsapp::class, 1);
    }

    public function test_el_trabajo_le_dice_a_meta_que_se_leyo(): void
    {
        (new MarcarLeidoWhatsapp('wamid.pregunta'))->handle(app(\App\Services\WhatsApp\CloudApi::class));

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/messages')
            && $r['status'] === 'read' && $r['message_id'] === 'wamid.pregunta');
    }

    public function test_con_el_envio_apagado_no_se_marca_nada(): void
    {
        $this->llega(['type' => 'text', 'text' => ['body' => 'Hola']]);
        Bus::fake([MarcarLeidoWhatsapp::class]);

        Conversaciones::marcarVista(self::CLIENTE);

        Bus::assertNotDispatched(MarcarLeidoWhatsapp::class);
    }

    // ── Mandar una foto o un documento ─────────────────────────────────────────

    public function test_caja_manda_una_foto_con_un_texto_y_queda_su_copia(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true]);
        $this->llega(['type' => 'text', 'text' => ['body' => '¿Me manda foto de la caja?']]);
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);

        Livewire::test(Pagina::class)
            ->call('abrir', self::CLIENTE)
            ->set('adjunto', UploadedFile::fake()->image('caja.png', 300, 200))
            ->set('texto', 'Así está guardada')
            ->call('enviar')
            ->assertSet('adjunto', null)
            ->assertSet('texto', '');

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/media'));
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/messages')
            && ($r['type'] ?? null) === 'image' && $r['image']['caption'] === 'Así está guardada');

        $foto = WhatsappMensaje::where('direccion', 'saliente')->where('tipo', 'image')->sole();
        $this->assertSame($caja->id, $foto->enviado_por);
        $this->assertSame('image/jpeg', $foto->media_mime);
        Storage::disk('local')->assertExists($foto->media_ruta);
        $this->assertSame('listo', $this->hilo()[$foto->id]['archivo']['estado']);
    }

    public function test_un_documento_va_con_su_nombre(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true]);
        $this->llega(['type' => 'text', 'text' => ['body' => 'Hola']]);
        $this->actingAs($this->usuario('admin'));

        Livewire::test(Pagina::class)
            ->call('abrir', self::CLIENTE)
            ->set('adjunto', UploadedFile::fake()->createWithContent('Lista de precios.pdf', "%PDF-1.4\n%prueba\n"))
            ->call('enviar');

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/messages')
            && ($r['type'] ?? null) === 'document' && $r['document']['filename'] === 'Lista de precios.pdf');
        $this->assertSame('Lista de precios.pdf', WhatsappMensaje::where('tipo', 'document')->value('media_nombre'));
    }

    public function test_no_se_manda_un_archivo_que_no_es_foto_ni_documento_ni_fuera_de_las_24_horas(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true]);
        $this->llega(['type' => 'text', 'text' => ['body' => 'Hola']]);
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(Pagina::class)
            ->call('abrir', self::CLIENTE)
            ->set('adjunto', UploadedFile::fake()->createWithContent('programa.zip', "PK\x03\x04zip"))
            ->assertSet('adjunto', null)
            ->assertNotified('No se puede mandar ese archivo');

        // Pasadas las 24 horas, WhatsApp no deja
        Carbon::setTestNow(now()->addHours(25));
        Livewire::test(Pagina::class)
            ->call('abrir', self::CLIENTE)
            ->set('adjunto', UploadedFile::fake()->image('caja.png'))
            ->call('enviar')
            ->assertNotified('No se envió el archivo');

        Http::assertNotSent(fn (Request $r): bool => str_ends_with($r->url(), '/media'));
    }

    // ── Los 90 días ─────────────────────────────────────────

    public function test_los_archivos_de_mas_de_90_dias_se_borran_y_la_conversacion_lo_dice(): void
    {
        Carbon::setTestNow('2026-08-01 10:00');
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-vieja', 'mime_type' => 'image/png']]);
        Carbon::setTestNow('2026-11-28 10:00');
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-nueva', 'mime_type' => 'image/png']]);

        [$vieja, $nueva] = WhatsappMensaje::where('tipo', 'image')->orderBy('id')->get()->all();
        $rutaVieja = $vieja->media_ruta;

        $this->assertSame(1, ArchivosWhatsapp::olvidarViejos());

        Storage::disk('local')->assertMissing($rutaVieja);
        Storage::disk('local')->assertExists($nueva->media_ruta);
        $this->assertSame('borrado', $this->hilo()[$vieja->id]['archivo']['estado']);
        $this->assertSame('listo', $this->hilo()[$nueva->id]['archivo']['estado']);
    }

    /** Franz las quitó el 23 de diciembre: la pantalla y el botón del chat. Los textos que escribieron quedan guardados. */
    public function test_ya_no_hay_respuestas_rapidas(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true]);
        $this->llega(['type' => 'text', 'text' => ['body' => 'Hola']]);
        $this->actingAs($this->usuario('admin'));

        Livewire::test(Pagina::class)->call('abrir', self::CLIENTE)
            ->assertSee('Escribe una respuesta')
            ->assertSee('Mandar una foto o un documento')
            ->assertDontSee('Respuestas rápidas');
        $this->get('/admin/whatsapp/respuestas-rapidas')->assertNotFound();
        $this->assertSame(5, \Illuminate\Support\Facades\DB::table('respuestas_rapidas')->count());
    }

    /** La imagen del aviso que recibió el cliente se ve en el chat (A, 23 de diciembre): antes salía solo el texto. */
    public function test_la_imagen_del_aviso_se_ve_en_el_chat(): void
    {
        $plantilla = config('encarbox.whatsapp_plantillas.aviso_con_imagen');
        $paquete = $this->paquete(['codigo' => 'ENB-IMG001', 'destinatario_telefono' => '+' . self::CLIENTE]);
        $this->saliente([
            'package_id' => $paquete->id,
            'tipo' => 'template',
            'plantilla' => $plantilla,
            'contenido' => null,
            'payload' => ['type' => 'template', 'template' => ['name' => $plantilla, 'language' => ['code' => 'es'], 'components' => [
                ['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['id' => 'm1']]]],
            ]]],
        ]);

        $conImagen = collect($this->hilo())->firstWhere('vista', 'plantilla');
        $this->assertSame(route('ticket.imagen', $paquete->id), $conImagen['imagen_plantilla']);

        // El aviso con PDF (encabezado de documento) no trae imagen
        $this->avisoEnviado();
        $this->assertNull(collect($this->hilo())->last()['imagen_plantilla']);

        // La ruta dibuja el PNG del ticket, con los datos de ahora, solo para quien registra
        $this->actingAs($this->usuario('cajero'))
            ->get(route('ticket.imagen', $paquete->id))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
        $this->actingAs($this->usuario('repartidor'))->get(route('ticket.imagen', $paquete->id))->assertForbidden();
    }

    /** Caja reacciona a un mensaje del cliente con un emoji (B, 23 de diciembre): se manda a Meta y queda pegado. */
    public function test_caja_reacciona_a_un_mensaje_del_cliente(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true]);
        $this->llega(['type' => 'text', 'text' => ['body' => '¿Ya llegó?']]);
        $entrante = WhatsappMensaje::where('direccion', 'entrante')->latest('id')->first();
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(Pagina::class)->call('abrir', self::CLIENTE)->call('reaccionar', $entrante->wamid, '❤️');

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/messages')
            && ($r['type'] ?? null) === 'reaction'
            && $r['reaction']['message_id'] === $entrante->wamid
            && $r['reaction']['emoji'] === '❤️');

        // Pegada a su mensaje en el hilo
        $this->assertSame('❤️', $this->hilo()[$entrante->id]['reaccion']);

        // No se reacciona con un emoji fuera de la lista ni a un mensaje que no existe: nada más sale a Meta
        $antes = count(Http::recorded());
        $this->assertFalse(Conversaciones::reaccionar(self::CLIENTE, $entrante->wamid, '🔥', null)['enviado']);
        $this->assertFalse(Conversaciones::reaccionar(self::CLIENTE, 'wamid.inexistente', '❤️', null)['enviado']);
        $this->assertCount($antes, Http::recorded());
    }

    /** Caja responde citando un mensaje (B): el globo que sale lleva la cita, y Meta recibe el context. */
    public function test_caja_responde_citando_un_mensaje(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true]);
        $this->llega(['type' => 'text', 'text' => ['body' => '¿Cuánto debo?']]);
        $entrante = WhatsappMensaje::where('direccion', 'entrante')->latest('id')->first();
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(Pagina::class)
            ->call('abrir', self::CLIENTE)
            ->call('citar', $entrante->wamid)
            ->assertSet('citando', $entrante->wamid)
            ->set('texto', 'Son Bs 3.')
            ->call('enviar')
            ->assertSet('citando', null)
            ->assertSet('texto', '');

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/messages')
            && ($r['type'] ?? null) === 'text'
            && ($r['context']['message_id'] ?? null) === $entrante->wamid);

        // El globo que sale muestra la cita a quién responde (Meta guarda context.message_id, no context.id)
        $saliente = WhatsappMensaje::where('direccion', 'saliente')->where('tipo', 'text')->latest('id')->first();
        $this->assertSame('Cliente', $this->hilo()[$saliente->id]['cita']['de']);
    }

    /** El panel muestra los paquetes del cliente, con lo que debe y el botón entregar (C, 23 de diciembre). */
    public function test_el_panel_muestra_los_paquetes_del_cliente(): void
    {
        $this->paquete(['codigo' => 'ENB-PAN001', 'destinatario_telefono' => '+' . self::CLIENTE, 'descripcion' => 'Zapatos', 'ubicacion' => 'B4', 'costo_almacenaje' => 3]);
        $this->paquete(['codigo' => 'ENB-PAN002', 'destinatario_telefono' => '+' . self::CLIENTE, 'estado' => 'entregado']);

        $lista = Conversaciones::paquetesDelContacto(self::CLIENTE);
        $this->assertCount(2, $lista);

        // El más nuevo primero; uno entregado no se vuelve a entregar ni debe nada
        $this->assertSame('ENB-PAN002', $lista[0]['codigo']);
        $this->assertSame('Entregado', $lista[0]['estado']);
        $this->assertNull($lista[0]['entregar']);
        $this->assertNull($lista[0]['a_cobrar']);

        $pendiente = collect($lista)->firstWhere('codigo', 'ENB-PAN001');
        $this->assertSame('Esperando', $pendiente['estado']);
        $this->assertSame('B4', $pendiente['casillero']);
        $this->assertNotNull($pendiente['entregar']);
        $this->assertGreaterThanOrEqual(3.0, $pendiente['a_cobrar']);
    }

    /** Fijar una conversación la pone arriba de la lista, con su estrella (D, 23 de diciembre). */
    public function test_fijar_pone_la_conversacion_arriba(): void
    {
        $this->saliente();                                  // CLIENTE, id menor
        $this->saliente(['telefono' => '59170000009']);     // otra, id mayor: iría primera

        $this->assertSame('59170000009', Conversaciones::lista()->first()['telefono']);

        Conversaciones::fijar(self::CLIENTE, true);
        $primera = Conversaciones::lista()->first();
        $this->assertSame(self::CLIENTE, $primera['telefono']);
        $this->assertTrue($primera['fijado']);

        Conversaciones::fijar(self::CLIENTE, false);
        $this->assertSame('59170000009', Conversaciones::lista()->first()['telefono']);
    }

    /** Marcar una conversación como no leída la vuelve a dejar como nueva (D). */
    public function test_marcar_no_leida_la_hace_figurar_como_nueva(): void
    {
        $this->llega(['type' => 'text', 'text' => ['body' => 'Hola']]);
        Conversaciones::marcarVista(self::CLIENTE);
        $this->assertSame(0, Conversaciones::cuantosSinLeer(self::CLIENTE));

        Conversaciones::marcarNoLeido(self::CLIENTE);
        $this->assertSame(1, Conversaciones::lista()->firstWhere('telefono', self::CLIENTE)['sin_leer']);
        $this->assertSame(1, Conversaciones::conNovedades());

        // Abrirla otra vez la deja leída
        Conversaciones::marcarVista(self::CLIENTE);
        $this->assertSame(0, Conversaciones::lista()->firstWhere('telefono', self::CLIENTE)['sin_leer']);
    }

    /** La nota interna se guarda, se puede borrar y nunca se le manda al cliente (D). */
    public function test_la_nota_interna_se_guarda_y_no_sale_a_meta(): void
    {
        Conversaciones::guardarNota(self::CLIENTE, '  Llamar mañana, debe Bs 6  ');
        $this->assertSame('Llamar mañana, debe Bs 6', Conversaciones::estadoConversacion(self::CLIENTE)['nota']);

        // Vaciarla la borra
        Conversaciones::guardarNota(self::CLIENTE, '');
        $this->assertNull(Conversaciones::estadoConversacion(self::CLIENTE)['nota']);

        Http::assertNothingSent();
    }

    public function test_la_pagina_dibuja_cada_tipo_de_mensaje_sin_errores(): void
    {
        config(['encarbox.whatsapp_api_enabled' => true]);
        $this->saliente(['wamid' => 'wamid.nuestro.1']);
        $this->avisoEnviado();
        $this->saliente(['tipo' => 'interactive', 'contenido' => '¿Lo recoge en la oficina?', 'payload' => ['type' => 'interactive', 'interactive' => ['type' => 'button', 'body' => ['text' => '¿Lo recoge?'], 'action' => ['buttons' => [['type' => 'reply', 'reply' => ['id' => 'RECOJO:1', 'title' => 'Sí, lo recojo']]]]]]]);
        $this->llega(['type' => 'image', 'image' => ['id' => 'media-foto', 'mime_type' => 'image/png', 'caption' => 'La caja']]);
        $this->llega(['type' => 'sticker', 'sticker' => ['id' => 'media-sticker', 'mime_type' => 'image/webp']]);
        $this->llega(['type' => 'reaction', 'reaction' => ['message_id' => 'wamid.nuestro.1', 'emoji' => '🙏']]);
        $this->llega(['type' => 'location', 'location' => ['latitude' => -17.39, 'longitude' => -66.157]]);
        $this->llega(['type' => 'unsupported']);

        $this->actingAs($this->usuario('cajero'));

        Livewire::withQueryParams(['tel' => self::CLIENTE])
            ->test(Pagina::class)
            ->assertSee('La caja')
            ->assertSee('Ver en Google Maps')
            ->assertSee('Sí, lo recojo')
            ->assertSee('🙏')
            ->assertSee('Mari 🌸');

        Livewire::withQueryParams([]);
    }
}
