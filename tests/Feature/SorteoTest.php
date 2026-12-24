<?php

namespace Tests\Feature;

use App\Filament\Pages\Sorteo as Pagina;
use App\Models\Sorteo;
use App\Models\WhatsappMensaje;
use App\Services\Sorteos;
use App\Services\WhatsApp\CloudApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** El sorteo con ruleta del live (App\Services\Sorteos): quién entra, quién gana y a quién se le escribe. */
class SorteoTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp.token' => 'x', 'services.whatsapp.phone_number_id' => '1', 'services.whatsapp.app_secret' => 'secreto']);
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.s.' . (++$this->n)]]])]);
    }

    private function escribe(string $telefono, string $texto): void
    {
        $cuerpo = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2', 'changes' => [['field' => 'messages',
            'value' => ['messaging_product' => 'whatsapp', 'messages' => [['from' => $telefono, 'id' => 'wamid.e.' . (++$this->n), 'timestamp' => (string) time(),
                'type' => 'text', 'text' => ['body' => $texto]]]]]]]]]);
        $this->call('POST', '/webhook/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $cuerpo, 'secreto')], $cuerpo)->assertOk();
    }

    private function sorteoCon(int $cuantos): Sorteo
    {
        $sorteo = Sorteo::create(['nombre' => 'Prueba', 'abierto' => true, 'numero_completo' => true]);
        foreach (range(1, $cuantos) as $i) {
            $sorteo->participantes()->create(['telefono' => '+5917000000' . $i, 'nombre' => 'Cliente ' . $i]);
        }

        return $sorteo;
    }

    public function test_que_mensaje_es_para_participar(): void
    {
        foreach (['encarbox', 'ENCARBOX', 'eNcarbox', ' Encarbox! 🎁', 'Hola, quiero participar en el sorteo encarbox',
            // Mal escrita o partida
            'eNcarobox', 'encarbo', 'encarvox', 'emcarbox', 'Encarbocs', 'encabox', 'en carbox', 'encar box', 'encarbox?',
            // Con su nombre
            'Encarbox Ana Rojas', 'Ana María Rojas Paz encarbox', 'encarobox soy Juan de la Cruz', 'Hola mi nombre es Luis Mamani, Encarbox',
            'Quiero participar del sorteo encarbox, feliz navidad'] as $si) {
            $this->assertTrue(Sorteos::pideParticipar($si), $si);
        }
        foreach (['Encarbox, ¿dónde está mi paquete?', 'hola', '', null, 'Feliz Navidad Encarbox', 'gracias encarbox', 'mi encargo', 'encargo',
            'Encarbox a que hora atienden', 'Hola Encarbox ya llego mi pedido', 'no quiero participar encarbox', 'Ana Rojas', 'en caja', 'me encanta',
            'Hola encarbox les escribo porque ayer dejé una bolsa roja en su oficina'] as $no) {
            $this->assertFalse(Sorteos::pideParticipar($no), (string) $no);
        }
    }

    public function test_el_cliente_entra_una_vez_y_a_quien_no_lo_es_se_le_dice_la_verdad(): void
    {
        $sorteo = Sorteo::create(['nombre' => 'Prueba', 'abierto' => true]);
        $this->paquete(['destinatario_nombre' => 'Ana Rojas Paz', 'destinatario_telefono' => '+59170000001',
            'remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '+59170000002']);

        $this->escribe('59170000001', 'Encarbox');
        $this->escribe('59170000001', 'encarbox');
        $this->escribe('59170000002', 'ENCARBOX');
        $this->escribe('59170000009', 'encarbox');

        $this->assertSame(['Ana Rojas', 'Tienda Sol'], $sorteo->participantes()->orderBy('id')->pluck('nombre')->all());
        $noEs = WhatsappMensaje::where('direccion', 'saliente')->where('telefono', '59170000009')->pluck('contenido')->all();
        $this->assertCount(1, $noEs);
        $this->assertStringContainsString('Este sorteo es para clientes', $noEs[0]);
        $this->assertStringContainsString('Ya participa', WhatsappMensaje::where('direccion', 'saliente')->where('telefono', '59170000001')->value('contenido'));
    }

    public function test_cerrado_no_entra_nadie_y_al_abrir_entran_los_que_ya_escribieron_hoy(): void
    {
        $this->paquete(['destinatario_telefono' => '+59170000001']);
        $this->escribe('59170000001', 'encarbox');
        $this->assertNull(Sorteos::actual());

        $this->actingAs($this->usuario('admin'));
        Livewire::test(Pagina::class)->call('abrir')->assertHasNoErrors();
        $this->assertSame(1, Sorteos::actual()->participantes()->count());
    }

    public function test_para_todos_entran_los_que_no_son_clientes_y_pueden_ganar(): void
    {
        $sorteo = Sorteo::create(['nombre' => 'Prueba', 'abierto' => true]);
        $this->escribe('59170000009', 'encarbox');
        $this->assertSame(0, $sorteo->participantes()->count());

        // Al marcar la casilla entra quien hoy recibió «es para clientes», y se le avisa
        $this->actingAs($this->usuario('admin'));
        WhatsappMensaje::where('direccion', 'entrante')->update(['perfil' => '🌸 Lucía  Paz 🌸']);
        Livewire::test(Pagina::class)->call('alternarParaTodos')->assertSee('no es cliente');
        $lucia = $sorteo->participantes()->sole();
        $this->assertSame(['Lucía Paz', false], [$lucia->nombre, $lucia->es_cliente]);
        $this->assertStringContainsString('¡Buenas noticias, Lucía Paz! 🎁 Abrimos el sorteo de Encarbox para todos: ahora sí', WhatsappMensaje::where('direccion', 'saliente')->latest('id')->value('contenido'));

        $this->escribe('59170000008', 'encarbox');
        $this->assertSame('Participante 0008', $sorteo->participantes()->latest('id')->value('nombre'));

        $ganan = [];
        for ($i = 0; $i < 60; $i++) {
            $ganan[] = Sorteos::sortear($sorteo, Sorteos::CANASTON)['ganador']->id;
            $sorteo->participantes()->update(['premio' => null, 'gano_at' => null]);
        }
        $this->assertCount(2, array_unique($ganan));

        Livewire::test(Pagina::class)->call('alternarParaTodos');
        $this->escribe('59170000007', 'encarbox');
        $this->assertSame(2, $sorteo->participantes()->count());
    }

    public function test_por_los_vasos_sale_cada_ganador_y_por_el_canaston_van_todos(): void
    {
        $sorteo = $this->sorteoCon(3);
        $this->actingAs($this->usuario('cajero'));

        $vasos = [];
        foreach ([3, 2, 1] as $i => $quedan) {
            $r = $this->postJson(route('sorteo.sortear'), ['premio' => 'vaso'])->assertOk()->assertJsonPath('ganador.premio', 'Vaso ' . ($i + 1));
            $this->assertCount($quedan, $r->json('participantes'));
            $vasos[] = $r->json('ganador.id');
        }
        $this->assertCount(3, array_unique($vasos));
        $this->postJson(route('sorteo.sortear'), ['premio' => 'vaso'])->assertStatus(422);

        // Todos tienen su vaso y todos van por el canastón
        $this->getJson(route('sorteo.estado'))->assertJsonCount(3, 'para_canaston')->assertJsonCount(0, 'participantes');
        $r = $this->postJson(route('sorteo.sortear'), ['premio' => 'canaston'])->assertOk()->assertJsonPath('ganador.premio', 'Canastón');
        $this->assertCount(3, $r->json('participantes'));
        $primero = $sorteo->participantes()->find($r->json('ganador.id'));
        $this->assertMatchesRegularExpression('/^Vaso \d \+ Canastón$/u', $primero->premio);
        $this->postJson(route('sorteo.sortear'), ['premio' => 'canaston'])->assertStatus(422);

        // Anulado el canastón, conserva su vaso y ya no sale; el canastón se sortea entre los demás
        Livewire::test(Pagina::class)->call('anular', $primero->id);
        $this->assertMatchesRegularExpression('/^Vaso \d$/', $primero->fresh()->premio);
        $this->assertNull($primero->fresh()->anulado_at);
        $r = $this->postJson(route('sorteo.sortear'), ['premio' => 'canaston'])->assertOk();
        $this->assertCount(2, $r->json('participantes'));
        $this->assertNotSame($primero->id, $r->json('ganador.id'));
    }

    public function test_un_vaso_anulado_se_sortea_de_nuevo_y_esa_persona_queda_afuera(): void
    {
        $sorteo = $this->sorteoCon(2);
        $this->actingAs($this->usuario('admin'));
        $id = Sorteos::sortear($sorteo, Sorteos::VASO)['ganador']->id;
        Livewire::test(Pagina::class)->call('anular', $id);

        $salio = Sorteos::sortear($sorteo, Sorteos::VASO);
        $this->assertSame('Vaso 1', $salio['premio']);
        $this->assertNotSame($id, $salio['ganador']->id);
        $this->assertNotContains($id, Sorteos::sortear($sorteo, Sorteos::CANASTON)['participantes']->pluck('id')->all());
    }

    public function test_quien_no_responde_vuelve_a_la_ruleta_sin_que_se_le_escriba(): void
    {
        $sorteo = $this->sorteoCon(1);
        $this->actingAs($this->usuario('cajero'));
        $p = Sorteos::sortear($sorteo, Sorteos::VASO)['ganador'];
        $this->postJson(route('sorteo.devolver', $p))->assertOk();
        $this->assertSame(1, $sorteo->participantes()->enJuego()->count());
        $this->assertSame(0, WhatsappMensaje::count());

        // Sale otra vez y confirma: ya no se puede devolver
        $this->assertSame('Vaso 1', Sorteos::sortear($sorteo, Sorteos::VASO)['premio']);
        $this->postJson(route('sorteo.avisar', $p))->assertOk();
        $this->postJson(route('sorteo.devolver', $p))->assertStatus(422);

        // No contesta por el canastón: conserva su vaso y puede volver a salir
        Sorteos::sortear($sorteo, Sorteos::CANASTON);
        $this->postJson(route('sorteo.devolver', $p))->assertOk();
        $this->assertSame('Vaso 1', $p->fresh()->premio);
        $this->assertNotNull($p->fresh()->avisado_at);
        $this->assertNotNull(Sorteos::sortear($sorteo, Sorteos::CANASTON));
        $this->assertSame(1, WhatsappMensaje::count());

        $this->actingAs($this->usuario('repartidor'));
        $this->postJson(route('sorteo.devolver', $p))->assertForbidden();
    }

    public function test_quien_ya_tenia_su_vaso_recibe_tambien_el_mensaje_del_canaston(): void
    {
        $sorteo = $this->sorteoCon(1);
        Sorteos::avisar(Sorteos::sortear($sorteo, Sorteos::VASO)['ganador'], app(CloudApi::class));
        Sorteos::avisar(Sorteos::sortear($sorteo, Sorteos::CANASTON)['ganador'], app(CloudApi::class));
        $this->assertSame(2, WhatsappMensaje::count());
        $this->assertStringContainsString('CANASTÓN', WhatsappMensaje::latest('id')->value('contenido'));
    }

    public function test_todos_los_de_la_ruleta_pueden_ganar(): void
    {
        $sorteo = $this->sorteoCon(3);
        $veces = [];
        for ($i = 0; $i < 300; $i++) {
            $id = Sorteos::sortear($sorteo, Sorteos::VASO)['ganador']->id;
            $veces[$id] = ($veces[$id] ?? 0) + 1;
            $sorteo->participantes()->update(['premio' => null, 'gano_at' => null]);
        }

        $this->assertCount(3, $veces);
        $this->assertGreaterThan(50, min($veces));
    }

    public function test_al_ganador_se_le_escribe_una_sola_vez(): void
    {
        $sorteo = $this->sorteoCon(1);
        $ganador = Sorteos::sortear($sorteo, Sorteos::VASO)['ganador'];
        $this->assertSame(0, WhatsappMensaje::count());

        $this->actingAs($this->usuario('admin'));
        $this->postJson(route('sorteo.avisar', $ganador))->assertOk()->assertJson(['avisado' => true]);
        $this->postJson(route('sorteo.avisar', $ganador))->assertOk();
        $this->assertSame(1, WhatsappMensaje::where('direccion', 'saliente')->count());
        $this->assertStringContainsString('VASO CON DISEÑO', WhatsappMensaje::value('contenido'));
        $this->assertTrue(Sorteos::avisar($ganador->fresh(), app(CloudApi::class)));
        $this->assertSame(1, WhatsappMensaje::count());
    }

    public function test_el_celular_sale_completo_o_con_los_ultimos_cuatro(): void
    {
        $this->sorteoCon(1);
        $this->actingAs($this->usuario('admin'));
        $this->getJson(route('sorteo.estado'))->assertJsonPath('participantes.0.celular', '70000001');
        Livewire::test(Pagina::class)->assertOk()->call('alternarNumero');
        $this->getJson(route('sorteo.estado'))->assertJsonPath('participantes.0.celular', '•••• 0001');
    }

    public function test_el_repartidor_y_quien_no_entro_no_lo_ven(): void
    {
        $sorteo = $this->sorteoCon(1);
        $this->get('/sorteo')->assertRedirect();
        $this->actingAs($this->usuario('repartidor'));
        $this->get('/sorteo')->assertForbidden();
        $this->getJson(route('sorteo.estado'))->assertForbidden();
        $this->postJson(route('sorteo.sortear'), ['premio' => 'vaso'])->assertForbidden();
        $this->postJson(route('sorteo.avisar', $sorteo->participantes()->first()))->assertForbidden();
        $this->assertFalse(Pagina::canAccess());
    }
}
