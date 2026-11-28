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

    /** La PC de la oficina pregunta qué hay para imprimir, como `impresion:atender` (con lo que cuenta de ella). */
    private function pregunta(array $desdeLaPc = []): array
    {
        return $this->postJson('/api/impresion/pendientes', $desdeLaPc, ['Authorization' => 'Bearer ' . self::CLAVE])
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
        // Sin noticias: nunca preguntó. La oficina abre a las 9:00 (desde el 28 de noviembre)
        $this->assertSame('sin_noticias', ColaImpresion::estado()['estado']);

        Carbon::setTestNow('2026-11-17 09:02:00');
        $this->pregunta();
        Carbon::setTestNow('2026-11-17 09:02:20');
        $this->pregunta();

        $estado = ColaImpresion::estado();
        $this->assertSame('conectada', $estado['estado']);
        $this->assertSame('Desde las 09:02.', $estado['detalle']);
        $this->assertSame([], ColaImpresion::cortesDeHoy());

        // 50 segundos callada (más de 45): desconectada, y el corte sigue abierto
        Carbon::setTestNow('2026-11-17 09:03:10');
        $estado = ColaImpresion::estado();
        $this->assertSame('desconectada', $estado['estado']);
        $this->assertSame('Dejó de responder a las 09:02.', $estado['detalle']);
        $this->assertNull(ColaImpresion::cortesDeHoy()[0]['hasta']);

        // Vuelve a las 09:05: un corte de 3 minutos, y conectada desde las 09:05
        Carbon::setTestNow('2026-11-17 09:05:00');
        $this->pregunta();
        $cortes = ColaImpresion::cortesDeHoy();
        $this->assertCount(1, $cortes);
        $this->assertSame('09:02', $cortes[0]['desde']->format('H:i'));
        $this->assertSame('09:05', $cortes[0]['hasta']->format('H:i'));
        $this->assertSame(3, $cortes[0]['minutos']);
        $this->assertSame('Desde las 09:05.', ColaImpresion::estado()['detalle']);

        // Apagada de noche: al otro día no es un corte, y ayer quedó atrás
        Carbon::setTestNow('2026-11-17 18:50:00');
        $this->pregunta();
        Carbon::setTestNow('2026-11-18 07:55:00');
        $estado = ColaImpresion::estado();
        $this->assertSame(['sin_conectar', 'Apagada'], [$estado['estado'], $estado['texto']]);
        $this->assertSame('La última vez que respondió fue ayer a las 18:50.', $estado['detalle']);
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

        // Un corte de un minuto: todavía nada que hacer, sigue verde (la campana avisa a los 2)
        Carbon::setTestNow('2026-11-17 10:01:00');
        $this->assertSame('verde', AvisosImpresora::paraElIcono()['color']);

        // Más de 2 minutos con la oficina abierta: rojo, como el aviso
        Carbon::setTestNow('2026-11-17 10:03:00');
        $this->assertSame('rojo', AvisosImpresora::paraElIcono()['color']);
        $this->assertSame('Impresora de la oficina: desconectada. Dejó de responder a las 10:00.', AvisosImpresora::paraElIcono()['texto']);

        // Con la oficina cerrada es lo normal: gris
        Carbon::setTestNow('2026-11-17 21:00:00');
        $this->assertSame('gris', AvisosImpresora::paraElIcono()['color']);

        // Al otro día, ya abierta la oficina y antes de que alguien encienda la PC: gris, no rojo
        Carbon::setTestNow('2026-11-18 09:30:00');
        $this->assertSame('gris', AvisosImpresora::paraElIcono()['color']);
        $this->assertStringStartsWith('Impresora de la oficina: todavía no se conectó hoy.', AvisosImpresora::paraElIcono()['texto']);

        // Conectada, pero con un ticket que no salió: rojo
        $this->pregunta();
        $this->ticket()->forceFill(['estado' => Impresion::FALLIDA])->save();
        $this->assertSame('rojo', AvisosImpresora::paraElIcono()['color']);
        $this->assertSame('Impresora de la oficina: conectada, pero 1 ticket no salió.', AvisosImpresora::paraElIcono()['texto']);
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
            $this->assertSame(['La impresora se desconectó | La PC de la oficina dejó de responder a las 10:00. Lo que pidas imprimir espera y sale solo cuando vuelva. En la oficina: revisa que la PC esté encendida y con internet, y que la ventana «Impresora de Encarbox» esté abierta (puede estar minimizada, abajo en la barra de tareas).'], $this->campana($usuario));
        }
        $this->assertSame([], $this->campana($repartidor));
        $this->assertSame(0, AvisosPanel::apagarResueltos());

        // Vuelve: se apaga solo, para todos
        Carbon::setTestNow('2026-11-17 10:04:00');
        $this->pregunta();
        $this->assertSame(2, AvisosPanel::apagarResueltos());
        $this->assertSame([], $this->campana($admin));

        // Otro corte a la tarde: un aviso nuevo (suena), que dice cuántas van
        Carbon::setTestNow('2026-11-17 15:20:00');
        $this->pregunta();
        Carbon::setTestNow('2026-11-17 15:23:00');
        AvisosImpresora::revisar();
        $this->assertSame(['La impresora se desconectó otra vez | La PC de la oficina dejó de responder a las 15:20 (es la 2.ª vez hoy). Lo que pidas imprimir espera y sale solo cuando vuelva. En la oficina: revisa que la PC esté encendida y con internet, y que la ventana «Impresora de Encarbox» esté abierta (puede estar minimizada, abajo en la barra de tareas).'], $this->campana($caja));
        $this->assertSame(2, $caja->notifications()->count());
        $id = $caja->unreadNotifications()->value('id');

        // Vuelve y al rato se corta de nuevo (una racha): el mismo aviso vuelve sin ver y al frente, sin crear otro
        Carbon::setTestNow('2026-11-17 15:25:00');
        $this->pregunta();
        $this->assertSame(2, AvisosPanel::apagarResueltos());
        Carbon::setTestNow('2026-11-17 15:40:00');
        $this->pregunta();
        Carbon::setTestNow('2026-11-17 15:43:00');
        AvisosImpresora::revisar();
        $this->assertSame([$id], $caja->unreadNotifications()->pluck('id')->all());
        $this->assertSame(2, $caja->notifications()->count());
        $this->assertStringContainsString('(es la 3.ª vez hoy)', $caja->unreadNotifications()->first()->data['body']);
        $this->assertTrue($caja->unreadNotifications()->first()->created_at->equalTo(now()));

        // Al cerrar la oficina se apaga
        Carbon::setTestNow('2026-11-17 19:00:00');
        $this->assertSame(2, AvisosPanel::apagarResueltos());
    }

    public function test_apagarla_para_cerrar_no_avisa(): void
    {
        $caja = $this->usuario('cajero');

        // La apagan a las 18:45 (la oficina cierra a las 19:00): es la última media hora, no se avisa
        Carbon::setTestNow('2026-11-17 18:45:00');
        $this->pregunta();
        Carbon::setTestNow('2026-11-17 18:50:00');
        AvisosImpresora::revisar();
        $this->assertSame([], $this->campana($caja));

        // A las 18:20 sí: falta para cerrar
        Carbon::setTestNow('2026-11-17 18:20:00');
        $this->pregunta();
        Carbon::setTestNow('2026-11-17 18:23:00');
        AvisosImpresora::revisar();
        $this->assertCount(1, $this->campana($caja));

        // Apagada en la última media hora: el ícono va en gris, no en verde ni en rojo
        Carbon::setTestNow('2026-11-17 18:45:00');
        $this->pregunta();
        Carbon::setTestNow('2026-11-17 18:50:00');
        $this->assertSame('gris', AvisosImpresora::paraElIcono()['color']);

        // Y a la noche no queda un corte abierto en la página
        Carbon::setTestNow('2026-11-17 20:00:00');
        $this->assertNull(collect(ColaImpresion::cortesDeHoy())->firstWhere('hasta', null));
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

        // El error que manda la PC es el de Windows, en inglés: se guarda en palabras del personal
        for ($i = 0; $i < ColaImpresion::INTENTOS; $i++) {
            $this->resultado($uno, false, 'Failed to copy file to printer');
        }

        $this->assertSame(Impresion::FALLIDA, $uno->fresh()->estado);
        $this->assertStringStartsWith('Windows no pudo mandarle el ticket', $uno->fresh()->error);
        $this->assertSame(['Un ticket no salió | Recibo R-01005 con 2 talones: Windows no lo aceptó 5 veces. Windows no pudo mandarle el ticket a la impresora de la PC de la oficina. Reinicia esa PC; si sigue, revisa que la impresora esté encendida, instalada y compartida. Si todavía hace falta, vuelve a imprimirlo en «Impresora»; si no, quítalo.'], $this->campana($caja));
        $primero = $caja->notifications()->value('id');

        // Otro que falla: el mismo aviso cambia, con la cuenta (no vuelve a sonar: es el mismo)
        for ($i = 0; $i < ColaImpresion::INTENTOS; $i++) {
            $this->resultado($dos, false, 'La impresora no responde');
        }
        foreach ([$admin, $caja] as $usuario) {
            $this->assertSame(['No salieron 2 tickets | El último: Comprobante de entrega ENB-K3A7UV. La impresora no responde. Si todavía hacen falta, vuelve a imprimirlos en «Impresora»; si no, quítalos.'], $this->campana($usuario));
        }
        $this->assertSame([$primero], $caja->notifications()->pluck('id')->all());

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
        $this->assertSame(['Un ticket venció | Recibo R-01006 esperó más de 3 horas sin salir y ya no va a salir solo. Si todavía hace falta, vuelve a imprimirlo en «Impresora»; si no, quítalo.'], $this->campana($caja));

        // Ya vencido no se repite
        Carbon::setTestNow(now()->addMinutes(2));
        AvisosImpresora::revisar();
        ColaImpresion::vencer();
        $this->assertCount(1, $this->campana($caja));

        // Volver a imprimirlo: pendiente como recién pedido (no vence enseguida), y el aviso se apaga
        $this->actingAs($caja);
        $armado = $recibo->created_at;
        $this->assertTrue(ColaImpresion::otraVez($recibo->id));
        $recibo->refresh();
        $this->assertSame(Impresion::PENDIENTE, $recibo->estado);
        $this->assertSame(0, $recibo->intentos);
        // Cuándo se armó no cambia; la espera cuenta desde que se volvió a pedir
        $this->assertTrue($recibo->created_at->equalTo($armado));
        $this->assertTrue($recibo->otra_vez_at->equalTo(now()));
        $this->assertSame($caja->id, $recibo->otra_vez_por);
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

        // Lo que espera se puede quitar: ya no sale, y queda quién lo quitó
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);
        $this->assertTrue(ColaImpresion::quitar($espera->id));
        $this->assertFalse(ColaImpresion::quitar($espera->id));
        $this->assertSame([Impresion::QUITADA, $caja->id], [$espera->fresh()->estado, $espera->fresh()->quitada_por]);
        $this->assertSame([], $this->pregunta());
    }

    public function test_reimprimir_desde_paquetes_reemplaza_al_que_no_salio(): void
    {
        $caja = $this->usuario('cajero');
        $viejo = $this->ticket('Recibo R-01009 con 1 talón', ['sin_vencer' => true]);
        $viejo->forceFill(['estado' => Impresion::FALLIDA, 'intentos' => 5])->save();
        AvisosImpresora::tickets(AvisosImpresora::FALLIDO, collect([$viejo]));
        $this->assertCount(1, $this->campana($caja));

        // "Reimprimir" en Paquetes arma el mismo ticket: el que no salió deja de figurar, y su aviso se apaga
        $nuevo = $this->ticket('Recibo R-01009 con 1 talón', ['sin_vencer' => true]);
        $this->assertNull(Impresion::find($viejo->id));
        $this->assertSame(1, AvisosPanel::apagarResueltos());

        // Pedido dos veces mientras espera: sale una sola
        $this->ticket('Recibo R-01009 con 1 talón', ['sin_vencer' => true]);
        $this->assertNull(Impresion::find($nuevo->id));
        $this->assertCount(1, $this->pregunta());
    }

    public function test_los_talones_de_dos_paquetes_del_mismo_recibo_son_dos_tickets(): void
    {
        // Con la PC desconectada, se reimprime el talón de uno y después el del otro (Cambiar casillero, por ejemplo)
        $maria = $this->paquete(['lote' => 'R-01005', 'destinatario_nombre' => 'María Fernández']);
        $juan = $this->paquete(['lote' => 'R-01005', 'destinatario_nombre' => 'Juan Pérez']);

        \App\Services\TicketTermico::imprimir(collect([$maria]), conTalones: true, conRecibo: false);
        \App\Services\TicketTermico::imprimir(collect([$juan]), conTalones: true, conRecibo: false);

        // Los dos esperan: no son el mismo ticket
        $this->assertSame([
            "1 talón de {$maria->codigo} (recibo R-01005)",
            "1 talón de {$juan->codigo} (recibo R-01005)",
        ], Impresion::query()->where('estado', Impresion::PENDIENTE)->orderBy('id')->pluck('descripcion')->all());

        // El mismo talón pedido otra vez, sí: sale uno solo
        \App\Services\TicketTermico::imprimir(collect([$maria]), conTalones: true, conRecibo: false);
        $this->assertSame(2, Impresion::query()->where('estado', Impresion::PENDIENTE)->count());
    }

    public function test_si_la_pc_avisa_tarde_que_salio_queda_enviado(): void
    {
        $ticket = $this->ticket('Comprobante de entrega ENB-K3A7UV');

        // Salió justo antes de un corte; mientras tanto se dio por vencido
        Carbon::setTestNow(now()->addHours(ColaImpresion::HORAS_DE_ESPERA)->addMinute());
        ColaImpresion::vencer();
        $this->assertSame(Impresion::VENCIDA, $ticket->fresh()->estado);

        // La PC vuelve y avisa que salió: salió
        $this->resultado($ticket, true);
        $this->assertSame(Impresion::IMPRESA, $ticket->fresh()->estado);

        // Un fallo que llega tarde no lo cambia
        $this->resultado($ticket, false, 'Failed to copy file to printer');
        $this->assertSame(Impresion::IMPRESA, $ticket->fresh()->estado);
    }

    public function test_los_cortes_quedan_aunque_se_borre_la_cache(): void
    {
        $this->pregunta();
        Carbon::setTestNow('2026-11-17 10:05:00');
        $this->pregunta();
        $this->assertCount(1, ColaImpresion::cortesDeHoy());

        // optimize:clear vacía la caché: los cortes y "conectada desde" están en la base
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertCount(1, ColaImpresion::cortesDeHoy());

        // Dos consultas juntas no anotan el mismo corte dos veces
        Carbon::setTestNow('2026-11-17 10:07:00');
        ColaImpresion::anotarConsulta();
        ColaImpresion::anotarConsulta();
        $this->assertCount(1, ColaImpresion::cortesDeHoy());

        // Al otro día, los de ayer van en el resumen de días anteriores
        Carbon::setTestNow('2026-11-18 09:00:00');
        $this->assertSame([], ColaImpresion::cortesDeHoy());
        $dias = ColaImpresion::cortesDeDiasAnteriores();
        $this->assertSame(1, $dias[0]['cuantos']);
        $this->assertSame(300, $dias[0]['segundos']);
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
        $this->assertSame([Impresion::QUITADA, $caja->id], [$espera->fresh()->estado, $espera->fresh()->quitada_por]);

        // Otra vez el mismo: ya cambió, no hace nada. Y figura en "Quitados hoy"
        Livewire::test(Impresora::class)
            ->assertSee('Quitados hoy')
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

    public function test_la_pc_cuenta_quien_atiende_y_por_que_se_corto(): void
    {
        $pc = ['pc' => 'OFICINA-1', 'impresora' => 'TICKET'];
        $this->pregunta($pc + ['primera' => true]);
        $this->assertSame(['OFICINA-1', 'TICKET', false, null], array_slice(array_values(ColaImpresion::laPc()), 0, 4));

        // Sin internet: la ventana intentó y falló (lo cuenta en la consulta que sale bien)
        Carbon::setTestNow('2026-11-17 10:05:00');
        $this->pregunta($pc + ['primera' => false, 'silencio' => 300, 'fallos' => 12, 'motivo' => 'sin internet (no se encontró el sistema)']);

        // La PC suspendida (o la ventana en pausa): no intentó nada en todo ese rato
        Carbon::setTestNow('2026-11-17 11:00:00');
        $this->pregunta($pc + ['primera' => false, 'silencio' => 3300, 'fallos' => 0]);

        // Se cerró la ventana, o se reinició la PC
        Carbon::setTestNow('2026-11-17 12:00:00');
        $this->pregunta($pc + ['primera' => true]);

        // Una ventana vieja no cuenta nada: el corte queda sin causa
        Carbon::setTestNow('2026-11-17 12:10:00');
        $this->pregunta();

        $this->assertSame([
            'sin internet (no se encontró el sistema)',
            'la PC estuvo suspendida o la ventana en pausa',
            'se abrió la ventana de nuevo (se cerró, o se reinició la PC)',
            null,
        ], array_column(ColaImpresion::cortesDeHoy(), 'causa'));
    }

    public function test_el_modo_de_prueba_y_dos_pc_se_ven_en_rojo(): void
    {
        // La PC quedó en el modo de prueba: guarda los tickets en un archivo
        $this->pregunta(['pc' => 'OFICINA-1', 'impresora' => 'archivo']);
        $this->assertTrue(ColaImpresion::laPc()['prueba']);
        $this->assertSame(['rojo', 'Impresora de la oficina: en modo de prueba, no imprime.'], array_values(array_slice(AvisosImpresora::paraElIcono(), 1)));

        // Dos PC preguntan a la vez
        $this->pregunta(['pc' => 'OFICINA-1', 'impresora' => 'TICKET']);
        Carbon::setTestNow(now()->addSeconds(3));
        $this->pregunta(['pc' => 'LAPTOP-FRANZ', 'impresora' => 'TICKET']);
        $this->assertSame('OFICINA-1', ColaImpresion::laPc()['otra']);
        $this->assertSame('Impresora de la oficina: dos PC atienden la impresora a la vez.', AvisosImpresora::paraElIcono()['texto']);

        // A los 2 minutos sin la otra, se olvida
        Carbon::setTestNow(now()->addMinutes(3));
        $this->pregunta(['pc' => 'LAPTOP-FRANZ', 'impresora' => 'TICKET']);
        $this->assertNull(ColaImpresion::laPc()['otra']);
    }

    public function test_una_pc_con_la_clave_equivocada_queda_anotada_sin_la_clave(): void
    {
        $ventana = ['Authorization' => 'Bearer otra-clave', 'User-Agent' => 'Encarbox-Impresora/1.0'];

        // Cualquiera en internet: sin el agente de la ventana, o con un nombre que no es de un equipo, no queda nada
        $this->postJson('/api/impresion/pendientes', ['pc' => 'OFICINA-1'], ['Authorization' => 'Bearer otra-clave'])->assertForbidden();
        $this->postJson('/api/impresion/pendientes', ['pc' => 'SOPORTE LLAME AL 71234567'], $ventana)->assertForbidden();
        $this->assertNull(ColaImpresion::laPc()['claveMala']);

        // La ventana, con la clave equivocada: queda la hora, nunca la clave; y el nombre solo si es el de la PC de siempre
        $this->postJson('/api/impresion/pendientes', ['pc' => 'OTRA-PC'], $ventana)->assertForbidden();
        $this->assertNull(ColaImpresion::laPc()['claveMala']['pc']);

        $this->pregunta(['pc' => 'OFICINA-1', 'impresora' => 'TICKET']);
        Carbon::setTestNow(now()->addMinute());
        $this->postJson('/api/impresion/pendientes', ['pc' => 'OFICINA-1'], $ventana)->assertForbidden();
        $this->assertSame('OFICINA-1', ColaImpresion::laPc()['claveMala']['pc']);
        $this->assertStringNotContainsString('otra-clave', json_encode(\Illuminate\Support\Facades\Cache::get('impresion.clave_mala')));

        $this->actingAs($this->usuario('cajero'));
        Livewire::test(Impresora::class)->assertSee('La PC «OFICINA-1» pregunta con una clave que no es la del sistema');
    }

    public function test_el_nombre_de_la_impresora_llega_sin_su_contrasena(): void
    {
        $this->pregunta(['pc' => 'OFICINA-1', 'impresora' => 'smb://franz:Clave123@PC2/TICKET']);

        $this->assertSame('smb://PC2/TICKET', ColaImpresion::laPc()['impresora']);
        $this->assertStringNotContainsString('Clave123', json_encode(\Illuminate\Support\Facades\Cache::get('impresion.pc')));
        $this->assertSame('smb://PC2/TICKET', ColaImpresion::sinCredenciales('smb://franz:Clave123@PC2/TICKET'));
        $this->assertSame('TICKET', ColaImpresion::sinCredenciales('TICKET'));
    }

    public function test_lo_que_no_salio_se_guarda_dos_dias_desde_que_dejo_de_servir(): void
    {
        // Un talón armado hace 3 días (un cierre largo) que recién hoy falla: sigue en "No salieron" aunque se pida otro ticket
        $talon = $this->ticket('Recibo R-01020 con 3 talones', ['sin_vencer' => true]);
        $talon->forceFill(['created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)])->saveQuietly();
        for ($i = 0; $i < ColaImpresion::INTENTOS; $i++) {
            $this->resultado($talon, false, 'Failed to copy file to printer');
        }
        $this->ticket('Recibo R-01021');
        $this->assertSame(Impresion::FALLIDA, $talon->fresh()?->estado);

        // Uno viejo que se vuelve a imprimir sigue en espera
        $this->actingAs($this->usuario('cajero'));
        $this->assertTrue(ColaImpresion::otraVez($talon->id));
        $this->ticket('Recibo R-01022');
        $this->assertSame(Impresion::PENDIENTE, $talon->fresh()?->estado);

        // Lo enviado hace más de 2 días, sí se borra; y lo enviado ya no guarda sus datos (de clientes)
        $enviado = $this->ticket('Cierre de caja');
        $this->resultado($enviado, true);
        $this->assertSame('', $enviado->fresh()->datos);
        Carbon::setTestNow(now()->addDays(ColaImpresion::DIAS_DE_CORTES));
        ColaImpresion::limpiar();
        $this->assertNull(Impresion::find($enviado->id));
        $this->assertNotNull(Impresion::find($talon->id));
    }

    public function test_un_quitado_que_igual_salio_queda_enviado(): void
    {
        $caja = $this->usuario('cajero');
        $ticket = $this->ticket('Recibo R-01012 con 2 talones', ['sin_vencer' => true]);

        // Lo quitan mientras la PC ya lo estaba imprimiendo: la PC avisa que salió
        $this->actingAs($caja);
        $this->assertTrue(ColaImpresion::quitar($ticket->id));
        $this->resultado($ticket, true);

        $ticket->refresh();
        $this->assertSame([Impresion::IMPRESA, $caja->id], [$ticket->estado, $ticket->quitada_por]);
        Livewire::test(Impresora::class)->assertSee('Salió igual: ya estaba saliendo cuando');
    }

    public function test_una_pantalla_vieja_no_deshace_lo_de_otra_persona(): void
    {
        $ana = $this->usuario('cajero', ['name' => 'Ana Rojas']);
        $franz = $this->usuario('admin');
        $ticket = $this->ticket('Recibo R-01005');
        $ticket->forceFill(['estado' => Impresion::FALLIDA, 'intentos' => 5])->save();

        // Franz abre "Quitar" viendo el ticket fallido; mientras tanto Ana lo vuelve a imprimir
        $this->actingAs($franz);
        $pagina = Livewire::test(Impresora::class)->mountAction('quitar', ['impresion' => $ticket->id, 'estado' => Impresion::FALLIDA]);

        $this->actingAs($ana);
        $this->assertTrue(ColaImpresion::otraVez($ticket->id, Impresion::FALLIDA));

        // Franz confirma: no se quita, y se le dice quién hizo qué
        $this->actingAs($franz);
        $pagina->callMountedAction()->assertNotified('Ese ticket ya cambió');
        $this->assertSame(Impresion::PENDIENTE, $ticket->fresh()->estado);
    }

    public function test_sin_permiso_las_acciones_dan_403_aunque_la_pagina_este_abierta(): void
    {
        $caja = $this->usuario('cajero');
        $ticket = $this->ticket('Recibo R-01030');
        $ticket->forceFill(['estado' => Impresion::FALLIDA])->save();

        // Caja abre la página y la ventana de "Quitar"; mientras tanto le desactivan la cuenta
        $this->actingAs($caja);
        $quitar = Livewire::test(Impresora::class)->mountAction('quitar', ['impresion' => $ticket->id]);
        $otraVez = Livewire::test(Impresora::class)->mountAction('otraVez', ['impresion' => $ticket->id]);
        $caja->forceFill(['activo' => false])->save();

        $quitar->call('callMountedAction')->assertForbidden();
        $otraVez->call('callMountedAction')->assertForbidden();
        $this->assertSame(Impresion::FALLIDA, $ticket->fresh()->estado);
    }

    public function test_la_otra_ventana_trabada_se_dice(): void
    {
        config(['encarbox.impresion_url' => 'https://encarbox.test']);
        file_put_contents(storage_path('app/impresion.latido'), (string) now()->subMinutes(10)->getTimestamp());
        $candado = fopen(storage_path('app/impresion.candado'), 'c');
        flock($candado, LOCK_EX | LOCK_NB);

        try {
            $this->assertSame(ImpresionAtender::YA_HAY_OTRA, Artisan::call('impresion:atender', ['--una-vez' => true]));
            $this->assertStringContainsString('no anda desde las 09:50', Artisan::output());
        } finally {
            flock($candado, LOCK_UN);
            fclose($candado);
            @unlink(storage_path('app/impresion.latido'));
        }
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

    public function test_la_pausa_por_clic_la_apaga_powershell_y_el_registro_dice_como_le_fue(): void
    {
        // Lo que contesta scripts/oficina/apagar-pausa-por-clic.ps1, en palabras para el registro de la PC de la oficina
        $como = new \ReflectionMethod(ImpresionAtender::class, 'comoLeFue');

        $this->assertSame([true, 'la edición rápida ya estaba apagada'], $como->invoke(null, 0, "ya\r\n"));
        $this->assertSame([true, 'PowerShell apagó la edición rápida'], $como->invoke(null, 0, "ok\r\n"));

        // Si no pudo, con el número de error de Windows
        $this->assertSame([false, 'no se pudo abrir la consola (error 5)'], $como->invoke(null, 1, "abrir 5\r\n"));
        $this->assertSame([false, 'no se pudo leer la consola (error 6)'], $como->invoke(null, 1, "leer 6\r\n"));
        $this->assertSame([false, 'Windows no dejó cambiar la consola (error 87)'], $como->invoke(null, 1, "cambiar 87\r\n"));
        $this->assertSame([false, 'Windows la dejó encendida'], $como->invoke(null, 1, "sigue\r\n"));

        // Un mensaje de Windows en español puede llegar en su página de códigos, no en UTF-8
        $this->assertSame([false, 'PowerShell: No se encontró el tipo'], $como->invoke(null, 1, "error No se encontr\xF3 el tipo\r\n"));

        // Antes de la palabra puede venir otra cosa (el aviso de los módulos de Windows PowerShell), y una marca al principio
        $this->assertSame([true, 'PowerShell apagó la edición rápida'], $como->invoke(null, 0, "\xEF\xBB\xBF#< CLIXML\r\n<Objs Version=\"1.1.0.1\"></Objs>\r\nok\r\n"));

        // Sin una de sus palabras (no pudo ni empezar el guion): cómo terminó y lo que dijo, en una línea
        $this->assertSame(
            [false, 'PowerShell terminó con 1: No se puede cargar el archivo porque la ejecución de scripts está deshabilitada.'],
            $como->invoke(null, 1, "No se puede cargar el archivo\r\nporque la ejecución de scripts está deshabilitada.\r\n"),
        );
    }

    public function test_si_powershell_se_cierra_de_golpe_el_registro_lo_dice_con_el_codigo_de_windows(): void
    {
        $como = new \ReflectionMethod(ImpresionAtender::class, 'comoLeFue');

        // 0xC0000005 (leyó o escribió donde no debía), como llega en Windows, con o sin signo
        $this->assertSame([false, 'PowerShell se cerró de golpe (0xC0000005)'], $como->invoke(null, -1073741819, ''));
        $this->assertSame([false, 'PowerShell se cerró de golpe (0xC0000005)'], $como->invoke(null, 3221225477, ''));
    }

    public function test_powershell_corre_el_guion_sin_el_perfil_de_la_cuenta_ni_preguntas(): void
    {
        $comando = (new \ReflectionMethod(ImpresionAtender::class, 'comandoPowershell'))->invoke(null);

        // Fuera de Windows no está el de Windows: queda el nombre, que en Windows se busca igual
        $this->assertSame('powershell.exe', $comando[0]);
        $this->assertSame(['-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File'], array_slice($comando, 1, 5));
        $this->assertFileExists($comando[6]);
        $this->assertStringEndsWith('apagar-pausa-por-clic.ps1', $comando[6]);
    }

    public function test_el_guion_de_powershell_va_sin_acentos_y_solo_apaga_la_edicion_rapida(): void
    {
        $guion = file_get_contents(base_path('scripts/oficina/apagar-pausa-por-clic.ps1'));

        // Windows PowerShell lee el archivo con la página de códigos de la PC: con acentos, cambiarían las letras
        $this->assertMatchesRegularExpression('/^[\x09\x0A\x0D\x20-\x7E]*$/', $guion);

        // La consola por su nombre, solo la edición rápida afuera y las opciones extendidas adentro, y lo comprueba
        $this->assertStringContainsString('CreateFileW("CONIN$", 0xC0000000, 3, IntPtr.Zero, 3, 0, IntPtr.Zero)', $guion);
        $this->assertStringContainsString('const uint EDICION_RAPIDA = 0x40;', $guion);
        $this->assertStringContainsString('const uint EXTENDIDAS = 0x80;', $guion);
        $this->assertStringContainsString('SetConsoleMode(consola, (modo & ~EDICION_RAPIDA) | EXTENDIDAS)', $guion);
        $this->assertStringContainsString('if (!GetConsoleMode(consola, out ahora) || (ahora & EDICION_RAPIDA) != 0)', $guion);

        // El texto de C# va entre comillas simples: con dobles, PowerShell cambiaría CONIN$ por una variable vacía
        $this->assertStringContainsString("Add-Type -IgnoreWarnings -TypeDefinition @'\n", $guion);

        // Sin el aviso de los módulos, que llegaría antes de la palabra
        $this->assertStringContainsString("\$ProgressPreference = 'SilentlyContinue'", $guion);

        // El texto de C# termina al principio de una línea: si no, PowerShell no lo reconoce y el guion no corre
        $this->assertMatchesRegularExpression("/^'@\$/m", $guion);

        // Termina con 0 solo si quedó apagada
        $this->assertStringContainsString("if (\$respuesta -eq 'ya' -or \$respuesta -eq 'ok') {\n    exit 0\n}\n\nexit 1\n", $guion);
    }

    public function test_la_ventana_de_la_oficina_no_usa_ffi(): void
    {
        // El 20 de noviembre, en la PC de la oficina, FFI hacía caer a PHP de golpe: dentro de la ventana, la cerraba una y
        // otra vez y dejó de imprimir. El .bat va con fin de línea de Windows: con el de Linux, cmd puede saltar mal a una
        // etiqueta
        $bat = file_get_contents(base_path('impresora-encarbox.bat'));

        $this->assertStringContainsString("\"%PHP%\" artisan impresion:atender\r\n", $bat);
        $this->assertStringNotContainsString('extension=ffi', $bat);
        $this->assertSame(substr_count($bat, "\n"), substr_count($bat, "\r\n"));

        $this->assertStringNotContainsString('FFI::', file_get_contents(app_path('Console/Commands/ImpresionAtender.php')));
    }

    public function test_el_instalador_hace_que_la_pc_no_se_suspenda_y_quitar_la_deja_como_estaba(): void
    {
        // 23 de noviembre: con la PC de la oficina suspendida, la ventana deja de preguntar y nada se imprime. Aquí no hay
        // Windows: se revisa lo que se puede sin correrlo
        $guion = file_get_contents(base_path('scripts/oficina/no-suspender.ps1'));
        $instalar = file_get_contents(base_path('instalar-impresora-al-encender.bat'));
        $quitar = file_get_contents(base_path('quitar-impresora-al-encender.bat'));

        // Windows PowerShell lee el archivo con la página de códigos de la PC: sin acentos
        $this->assertMatchesRegularExpression('/^[\x09\x0A\x0D\x20-\x7E]*$/', $guion);

        // Solo lo de enchufada (AC), y suspender e hibernar
        $this->assertStringContainsString('powercfg /setacvalueindex SCHEME_CURRENT SUB_SLEEP', $guion);
        $this->assertStringNotContainsString('setdcvalueindex', $guion);
        $this->assertStringContainsString("@('STANDBYIDLE', 'HIBERNATEIDLE')", $guion);

        // Lo de antes se guarda una sola vez: correr el instalador de nuevo no pisa lo que había con el "nunca"
        $this->assertStringContainsString("if (-not (Test-Path -LiteralPath \$Archivo)) {\n            (\$antes", $guion);
        // Y se comprueba leyéndolo otra vez
        $this->assertStringContainsString('if ((Leer $a) -ne 0)', $guion);

        // Los dos .bat lo llaman con el mismo archivo, y van con fin de línea de Windows
        $llamada = 'powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "%%~dp0scripts\\oficina\\no-suspender.ps1" -Accion %s -Archivo "%%~dp0storage\\app\\suspender-antes.txt"' . "\r\n";
        $this->assertStringContainsString(sprintf($llamada, 'apagar'), $instalar);
        $this->assertStringContainsString(sprintf($llamada, 'volver'), $quitar);
        foreach ([$instalar, $quitar] as $bat) {
            $this->assertSame(substr_count($bat, "\n"), substr_count($bat, "\r\n"));
        }

        // Si no puede, el instalador lo dice y no corta: el acceso directo y la pausa por clic ya quedaron
        $this->assertLessThan(strpos($instalar, 'Listo, para la cuenta'), strpos($instalar, '-Accion apagar'));
        $this->assertStringContainsString("if errorlevel 1 (\r\n    echo Puedes hacerlo a mano:", $instalar);

        // Lo guardado no va a git
        $this->assertStringContainsString("*\n", file_get_contents(storage_path('app/.gitignore')));
    }
}
