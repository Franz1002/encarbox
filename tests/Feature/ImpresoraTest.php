<?php

namespace Tests\Feature;

use App\Console\Commands\ImpresionAtender;
use App\Filament\Pages\Impresora;
use App\Models\Impresion;
use App\Models\User;
use App\Notifications\AvisoPanel;
use App\Services\Avisos\AvisosImpresora;
use App\Services\Avisos\AvisosPanel;
use App\Services\ColaImpresion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * La impresora de la oficina en el panel (desde el 20 de noviembre): la página "Impresora" y el ícono de arriba (quién
 * los ve), el estado y los cortes, "Volver a imprimir" y "Quitar", y sus avisos en la campana (se desconectó, un ticket
 * no salió, un ticket venció). Y que la ventana de la oficina termine con su código propio si ya hay otra abierta.
 */
class ImpresoraTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'clave-de-prueba-impresora';

    protected function setUp(): void
    {
        parent::setUp();
        // Un martes a media mañana, con la oficina abierta y la impresión en espera encendida (como en el hosting)
        Carbon::setTestNow('2026-11-17 10:00:00');
        config(['encarbox.impresion' => 'cola', 'encarbox.impresion_token' => self::CLAVE]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** La PC de la oficina pregunta qué hay para imprimir, como `impresion:atender`. */
    private function pregunta(): array
    {
        return $this->postJson('/api/impresion/pendientes', [], ['Authorization' => 'Bearer ' . self::CLAVE])
            ->assertOk()
            ->json('trabajos');
    }

    /** La PC de la oficina avisa cómo le fue con un ticket. */
    private function resultado(Impresion $impresion, bool $impresa, ?string $error = null): void
    {
        $this->postJson("/api/impresion/{$impresion->id}/resultado", ['impresa' => $impresa, 'error' => $error], ['Authorization' => 'Bearer ' . self::CLAVE])
            ->assertOk();
    }

    private function ticket(string $descripcion = 'Recibo R-01005 con 2 talones', array $datos = []): Impresion
    {
        return ColaImpresion::encolar($descripcion, "\x1b@ticket", (bool) ($datos['sin_vencer'] ?? false));
    }

    /** Los títulos de la campana de esa persona, sin ver, de los avisos de la impresora. */
    private function campana(User $usuario): array
    {
        return $usuario->unreadNotifications()
            ->where('type', AvisoPanel::class)
            ->get()
            ->filter(fn ($n): bool => in_array($n->data['aviso']['tipo'] ?? null, AvisosImpresora::TIPOS, true))
            // Se guardan escapados (AvisosPanel::datos): aquí se leen como los ve el personal
            ->map(fn ($n): string => html_entity_decode($n->data['title'] . ' | ' . $n->data['body'], ENT_QUOTES))
            ->values()
            ->all();
    }

    public function test_la_pagina_y_el_icono_son_de_administradores_y_caja(): void
    {
        foreach (['admin', 'cajero'] as $rol) {
            $this->actingAs($this->usuario($rol));
            $this->get(Impresora::getUrl())->assertOk()->assertSee('Cortes de hoy');
            // El ícono, arriba en todas las pantallas
            $this->get(route('filament.admin.auth.profile'))->assertOk()->assertSee('eb-impresora', false);
        }

        $this->actingAs($this->usuario('repartidor'));
        $this->get(Impresora::getUrl())->assertForbidden();
        $this->get(route('filament.admin.auth.profile'))->assertOk()->assertDontSee('eb-impresora', false);
    }

    public function test_sin_la_impresion_en_espera_no_hay_pagina_ni_icono(): void
    {
        // En la PC de la oficina o en la laptop el sistema imprime directo: no hay nada que mirar
        config(['encarbox.impresion' => 'directa']);
        $this->actingAs($this->usuario('admin'));

        $this->get(Impresora::getUrl())->assertForbidden();
        $this->get(route('filament.admin.auth.profile'))->assertOk()->assertDontSee('eb-impresora', false);
    }

    public function test_el_estado_y_los_cortes_de_hoy(): void
    {
        // Sin noticias: nunca preguntó
        $this->assertSame('sin_noticias', ColaImpresion::estado()['estado']);

        Carbon::setTestNow('2026-11-17 08:02:00');
        $this->pregunta();
        Carbon::setTestNow('2026-11-17 08:02:20');
        $this->pregunta();

        $estado = ColaImpresion::estado();
        $this->assertSame('conectada', $estado['estado']);
        $this->assertSame('Desde las 08:02.', $estado['detalle']);
        $this->assertSame([], ColaImpresion::cortesDeHoy());

        // 40 segundos callada: desconectada, y el corte sigue abierto
        Carbon::setTestNow('2026-11-17 08:03:00');
        $estado = ColaImpresion::estado();
        $this->assertSame('desconectada', $estado['estado']);
        $this->assertSame('Dejó de responder a las 08:02.', $estado['detalle']);
        $this->assertNull(ColaImpresion::cortesDeHoy()[0]['hasta']);

        // Vuelve a las 08:05: un corte de 3 minutos, y conectada desde las 08:05
        Carbon::setTestNow('2026-11-17 08:05:00');
        $this->pregunta();
        $cortes = ColaImpresion::cortesDeHoy();
        $this->assertCount(1, $cortes);
        $this->assertSame('08:02', $cortes[0]['desde']->format('H:i'));
        $this->assertSame('08:05', $cortes[0]['hasta']->format('H:i'));
        $this->assertSame(3, $cortes[0]['minutos']);
        $this->assertSame('Desde las 08:05.', ColaImpresion::estado()['detalle']);

        // Apagada de noche: al otro día no es un corte, y ayer quedó atrás
        Carbon::setTestNow('2026-11-17 19:10:00');
        $this->pregunta();
        Carbon::setTestNow('2026-11-18 07:55:00');
        $this->assertSame('La última vez que respondió fue ayer a las 19:10.', ColaImpresion::estado()['detalle']);
        $this->assertSame([], ColaImpresion::cortesDeHoy());
        $this->pregunta();
        $this->assertSame([], ColaImpresion::cortesDeHoy());
        $this->assertSame('Desde las 07:55.', ColaImpresion::estado()['detalle']);
    }

    public function test_el_icono_verde_rojo_o_gris(): void
    {
        $this->pregunta();
        $this->assertSame('verde', AvisosImpresora::paraElIcono()['color']);
        $this->assertStringStartsWith('Impresora de la oficina: conectada.', AvisosImpresora::paraElIcono()['texto']);

        // Desconectada con la oficina abierta: rojo
        Carbon::setTestNow(now()->addMinute());
        $this->assertSame('rojo', AvisosImpresora::paraElIcono()['color']);

        // Con la oficina cerrada es lo normal: gris
        Carbon::setTestNow('2026-11-17 21:00:00');
        $this->assertSame('gris', AvisosImpresora::paraElIcono()['color']);
    }

    public function test_la_campana_trae_el_estado_para_el_icono(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $this->pregunta();

        $this->getJson(route('filament.admin.avisos.campana'))
            ->assertOk()
            ->assertJsonPath('impresora.estado', 'conectada')
            ->assertJsonPath('impresora.color', 'verde');

        config(['encarbox.impresion' => 'directa']);
        $this->getJson(route('filament.admin.avisos.campana'))->assertOk()->assertJsonMissingPath('impresora');
    }

    public function test_se_desconecto_avisa_en_horario_una_vez_por_corte(): void
    {
        $admin = $this->usuario('admin');
        $caja = $this->usuario('cajero');
        $repartidor = $this->usuario('repartidor');
        $this->pregunta();

        // Menos de 2 minutos: todavía no
        Carbon::setTestNow('2026-11-17 10:01:30');
        AvisosImpresora::revisar();
        $this->assertSame([], $this->campana($caja));

        Carbon::setTestNow('2026-11-17 10:02:30');
        AvisosImpresora::revisar();
        AvisosImpresora::revisar();
        foreach ([$admin, $caja] as $usuario) {
            $this->assertSame(['La impresora se desconectó | La PC de la oficina dejó de responder a las 10:00. Revisa que la ventana «Impresora de Encarbox» siga abierta y que haya internet.'], $this->campana($usuario));
        }
        $this->assertSame([], $this->campana($repartidor));
        $this->assertSame(0, AvisosPanel::apagarResueltos());

        // Vuelve: se apaga solo, para todos
        Carbon::setTestNow('2026-11-17 10:04:00');
        $this->pregunta();
        $this->assertSame(2, AvisosPanel::apagarResueltos());
        $this->assertSame([], $this->campana($admin));

        // Otro corte, otro aviso; y al cerrar la oficina también se apaga
        Carbon::setTestNow('2026-11-17 18:57:00');
        $this->pregunta();
        Carbon::setTestNow('2026-11-17 18:59:30');
        AvisosImpresora::revisar();
        $this->assertCount(1, $this->campana($caja));
        Carbon::setTestNow('2026-11-17 19:00:00');
        $this->assertSame(2, AvisosPanel::apagarResueltos());
    }

    public function test_sin_aviso_de_noche_ni_si_no_se_conecto_hoy(): void
    {
        $caja = $this->usuario('cajero');

        // De noche, con la PC apagada desde las 19:10
        Carbon::setTestNow('2026-11-17 19:10:00');
        $this->pregunta();
        Carbon::setTestNow('2026-11-17 22:00:00');
        AvisosImpresora::revisar();

        // Al otro día, antes de que alguien encienda la PC
        Carbon::setTestNow('2026-11-18 09:00:00');
        AvisosImpresora::revisar();

        $this->assertSame([], $this->campana($caja));
    }

    public function test_un_ticket_que_falla_cinco_veces_avisa_y_se_agrupa(): void
    {
        $admin = $this->usuario('admin');
        $caja = $this->usuario('cajero');
        $uno = $this->ticket('Recibo R-01005 con 2 talones');
        $dos = $this->ticket('Comprobante de entrega ENB-K3A7UV');

        for ($i = 0; $i < ColaImpresion::INTENTOS; $i++) {
            $this->resultado($uno, false, 'No se pudo abrir la impresora compartida "TICKET"');
        }

        $this->assertSame(Impresion::FALLIDA, $uno->fresh()->estado);
        $this->assertSame(['Un ticket no salió | Recibo R-01005 con 2 talones: la impresora falló 5 veces (No se pudo abrir la impresora compartida "TICKET"). Revisa la impresora y vuelve a imprimirlo en «Impresora».'], $this->campana($caja));

        // Otro que falla: un solo aviso, con la cuenta
        for ($i = 0; $i < ColaImpresion::INTENTOS; $i++) {
            $this->resultado($dos, false, 'Sin papel');
        }
        foreach ([$admin, $caja] as $usuario) {
            $this->assertSame(['No salieron 2 tickets | El último: Comprobante de entrega ENB-K3A7UV (Sin papel). Revisa la impresora y vuelve a imprimirlos en «Impresora».'], $this->campana($usuario));
        }

        // Uno se vuelve a imprimir: el aviso sigue (falta el otro); el otro se quita: se apaga
        $this->actingAs($caja);
        $this->assertTrue(ColaImpresion::otraVez($uno->id));
        $this->assertSame(0, AvisosPanel::apagarResueltos());
        $this->assertTrue(ColaImpresion::quitar($dos->id));
        $this->assertSame(2, AvisosPanel::apagarResueltos());
    }

    public function test_un_ticket_que_vence_avisa_una_vez(): void
    {
        $caja = $this->usuario('cajero');
        $recibo = $this->ticket('Recibo R-01006');
        $talon = $this->ticket('Talón #1024', ['sin_vencer' => true]);

        // A las 3 horas, el recibo vence (aunque la PC no pregunte: lo revisa la campana); el talón espera
        Carbon::setTestNow(now()->addHours(ColaImpresion::HORAS_DE_ESPERA)->addMinute());
        AvisosImpresora::revisar();
        $this->assertSame(Impresion::VENCIDA, $recibo->fresh()->estado);
        $this->assertSame(Impresion::PENDIENTE, $talon->fresh()->estado);
        $this->assertSame(['Un ticket venció | Recibo R-01006 esperó más de 3 horas sin salir y ya no va a salir solo. Si todavía hace falta, vuelve a imprimirlo en «Impresora».'], $this->campana($caja));

        // Ya vencido no se repite
        Carbon::setTestNow(now()->addMinutes(2));
        AvisosImpresora::revisar();
        ColaImpresion::vencer();
        $this->assertCount(1, $this->campana($caja));

        // Volver a imprimirlo: pendiente como recién pedido (no vence enseguida), y el aviso se apaga
        $this->actingAs($caja);
        $this->assertTrue(ColaImpresion::otraVez($recibo->id));
        $recibo->refresh();
        $this->assertSame(Impresion::PENDIENTE, $recibo->estado);
        $this->assertSame(0, $recibo->intentos);
        $this->assertTrue($recibo->created_at->equalTo(now()));
        $this->assertSame($caja->id, $recibo->user_id);
        $this->assertSame([], ColaImpresion::vencer()->all());
        $this->assertSame(1, AvisosPanel::apagarResueltos());
    }

    public function test_volver_a_imprimir_y_quitar_solo_cuando_se_puede(): void
    {
        $impreso = $this->ticket('Cierre de caja');
        $this->pregunta();
        $this->resultado($impreso, true);
        $espera = $this->ticket('Recibo R-01007');

        // Lo impreso no se vuelve a imprimir ni se quita desde aquí; lo que espera no se "vuelve a imprimir"
        $this->assertFalse(ColaImpresion::otraVez($impreso->id));
        $this->assertFalse(ColaImpresion::quitar($impreso->id));
        $this->assertFalse(ColaImpresion::otraVez($espera->id));

        // Lo que espera se puede quitar: ya no sale
        $this->assertTrue(ColaImpresion::quitar($espera->id));
        $this->assertFalse(ColaImpresion::quitar($espera->id));
        $this->assertSame([], $this->pregunta());
    }

    public function test_la_pagina_vuelve_a_imprimir_y_quita(): void
    {
        $caja = $this->usuario('cajero');
        $fallido = $this->ticket('Recibo R-01008');
        $fallido->forceFill(['estado' => Impresion::FALLIDA, 'intentos' => 5, 'error' => '<b>Sin papel</b>'])->save();
        $espera = $this->ticket('Talón #1030', ['sin_vencer' => true]);

        $this->actingAs($caja);
        Livewire::test(Impresora::class)
            ->assertSee('No salieron')
            ->assertSee('Recibo R-01008')
            // Lo que manda la PC se ve tal cual, nunca como HTML
            ->assertSeeHtml('&lt;b&gt;Sin papel&lt;/b&gt;')
            ->assertSee('Talón #1030')
            ->callAction('otraVez', arguments: ['impresion' => $fallido->id])
            ->assertNotified('Vuelve a imprimirse')
            ->callAction('quitar', arguments: ['impresion' => $espera->id])
            ->assertNotified('Ticket quitado');

        $this->assertSame(Impresion::PENDIENTE, $fallido->fresh()->estado);
        $this->assertNull(Impresion::find($espera->id));

        // Otra vez el mismo: ya cambió, no hace nada
        Livewire::test(Impresora::class)
            ->callAction('quitar', arguments: ['impresion' => $espera->id])
            ->assertNotified('Ese ticket ya cambió');
    }

    public function test_el_repartidor_no_puede_usar_las_acciones(): void
    {
        $ticket = $this->ticket();
        $ticket->forceFill(['estado' => Impresion::FALLIDA])->save();

        $this->actingAs($this->usuario('repartidor'));
        Livewire::test(Impresora::class)->assertForbidden();

        $this->assertSame(Impresion::FALLIDA, $ticket->fresh()->estado);
    }

    public function test_la_ventana_de_la_oficina_termina_con_su_codigo_si_ya_hay_otra(): void
    {
        config(['encarbox.impresion_url' => 'https://encarbox.test']);

        // Otra ventana tiene el candado
        $candado = fopen(storage_path('app/impresion.candado'), 'c');
        $this->assertTrue(flock($candado, LOCK_EX | LOCK_NB));

        try {
            $this->assertSame(ImpresionAtender::YA_HAY_OTRA, Artisan::call('impresion:atender', ['--una-vez' => true]));
            $this->assertStringContainsString('Ya hay otra ventana', Artisan::output());
        } finally {
            flock($candado, LOCK_UN);
            fclose($candado);
        }
    }
}
