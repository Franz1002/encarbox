<?php

namespace Tests\Feature;

use App\Filament\Widgets\Visitas\DeDondeVienen;
use App\Filament\Widgets\Visitas\PaginasMasVistas;
use App\Filament\Widgets\Visitas\ResumenVisitas;
use App\Filament\Widgets\Visitas\VisitasPorDiaChart;
use App\Models\Vendedor;
use App\Models\Visita;
use App\Services\VisitasSitio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El contador de visitas del sitio (30 de noviembre, a pedido de Franz): cada página del sitio lleva una ficha cifrada
 * que devuelve cuando se ve (public/js/visitas-sitio.js); sin cookies propias ni datos de la persona. No cuentan los
 * robots, el personal con la sesión del panel ni la demo.
 */
class VisitasSitioTest extends TestCase
{
    use RefreshDatabase;

    private const ANDROID = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';

    private const WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const TABLETA = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    /** El navegador de TikTok en Android, como lo dice el de verdad. */
    private const TIKTOK = 'Mozilla/5.0 (Linux; Android 12; SM-A135M Build/SP1A.210812.016; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/119.0.6045.193 Mobile Safari/537.36 trill_310405 JsSdk/1.0 NetType/WIFI Channel/googleplay AppName/trill app_version/31.4.5 ByteLocale/es Region/BO BytedanceWebview/d8a21c6';

    private const INSTAGRAM = 'Mozilla/5.0 (Linux; Android 13; SM-A135M Build/TP1A.220624.014; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/119.0.6045.193 Mobile Safari/537.36 Instagram 309.1.0.41.113 Android (33/13; 450dpi; 1080x2208; samsung; SM-A135M; a13; exynos850; es_US; 541635890)';

    /** Un celular CUBOT: dice «BOT» en su nombre y es una persona. */
    private const CUBOT = 'Mozilla/5.0 (Linux; Android 11; CUBOT P50 Build/RP1A.200720.011; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/119.0.6045.193 Mobile Safari/537.36';

    private const IP = '203.0.113.45';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Abre una página como lo haría un navegador. */
    private function abrir(string $url, string $agente = self::ANDROID, ?string $antes = null, string $ip = self::IP): TestResponse
    {
        $servidor = ['HTTP_USER_AGENT' => $agente, 'REMOTE_ADDR' => $ip];
        if ($antes !== null) {
            $servidor['HTTP_REFERER'] = $antes;
        }

        return $this->call('GET', $url, [], [], [], $servidor);
    }

    /** La ficha que la página lleva para devolver al verse (o null si no la lleva). */
    private function fichaDe(TestResponse $respuesta): ?string
    {
        return preg_match('/data-ficha="([^"]+)"/', (string) $respuesta->getContent(), $m) === 1 ? html_entity_decode($m[1]) : null;
    }

    /** Lo que hace el guion cuando la página se ve. */
    private function seVe(?string $ficha, string $agente = self::ANDROID, string $ip = self::IP): TestResponse
    {
        return $this->call('POST', '/visita', ['ficha' => $ficha], [], [], ['HTTP_USER_AGENT' => $agente, 'REMOTE_ADDR' => $ip]);
    }

    /** Abre la página y la ve: la visita que queda anotada (o null). */
    private function visitar(string $url, string $agente = self::ANDROID, ?string $antes = null, string $ip = self::IP): ?Visita
    {
        $ficha = $this->fichaDe($this->abrir($url, $agente, $antes, $ip)->assertOk());
        $this->assertNotNull($ficha, "La página {$url} no lleva el contador");
        $this->seVe($ficha, $agente, $ip)->assertNoContent();

        return Visita::query()->latest('id')->first();
    }

    public function test_una_pagina_que_se_ve_queda_contada_sin_datos_de_la_persona(): void
    {
        Carbon::setTestNow('2026-11-30 10:15:00');

        $respuesta = $this->abrir('/tarifas')->assertOk();
        $respuesta->assertSee('js/visitas-sitio.js', false);
        $ficha = $this->fichaDe($respuesta);
        $this->assertNotNull($ficha);
        // Abrirla no cuenta: cuenta cuando se ve (el navegador pudo cargarla por adelantado)
        $this->assertSame(0, Visita::count());

        $this->seVe($ficha)->assertNoContent();

        $visita = Visita::sole();
        $this->assertSame('2026-11-30', $visita->fecha->toDateString());
        $this->assertSame('tarifas', $visita->pagina);
        $this->assertSame('directo', $visita->origen);
        $this->assertFalse($visita->anuncio);
        $this->assertNull($visita->sitio);
        $this->assertSame('celular', $visita->dispositivo);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $visita->visitante);

        // Ni la conexión ni el navegador quedan guardados, en ningún lado de la fila
        $fila = json_encode(Visita::query()->toBase()->first());
        $this->assertStringNotContainsString(self::IP, $fila);
        $this->assertStringNotContainsString('Android', $fila);
    }

    public function test_una_ficha_cuenta_una_vez_y_una_inventada_no_cuenta(): void
    {
        $ficha = $this->fichaDe($this->abrir('/'));

        $this->seVe($ficha)->assertNoContent();
        $this->seVe($ficha)->assertNoContent();
        $this->assertSame(1, Visita::count());

        // Una ficha que no salió de aquí, vacía o sin nada: no cuenta, y la respuesta es la misma
        $this->seVe('eyJpdiI6ImZhbHNhIn0=')->assertNoContent();
        $this->seVe('')->assertNoContent();
        $this->call('POST', '/visita', [], [], [], ['HTTP_USER_AGENT' => self::ANDROID])->assertNoContent();
        $this->assertSame(1, Visita::count());
    }

    public function test_volver_a_cargar_la_pagina_no_es_otra_visita(): void
    {
        // Llega desde Google y vuelve a cargar la página (o el seguimiento se recarga solo al cambiar el estado)
        $this->visitar('/', self::ANDROID, 'https://www.google.com/');
        $ficha = $this->fichaDe($this->abrir('/', self::ANDROID, 'https://www.google.com/'));
        $this->call('POST', '/visita', ['ficha' => $ficha, 'vuelta' => '1'], [], [], ['HTTP_USER_AGENT' => self::ANDROID, 'REMOTE_ADDR' => self::IP])
            ->assertNoContent();

        // Dos páginas vistas, una sola visita
        $this->assertSame(['google', VisitasSitio::INTERNO], Visita::query()->orderBy('id')->pluck('origen')->all());
    }

    public function test_una_ficha_vieja_ya_no_cuenta(): void
    {
        Carbon::setTestNow('2026-11-30 08:00:00');
        $ficha = $this->fichaDe($this->abrir('/'));

        // Una pestaña que se mira 13 horas después
        Carbon::setTestNow('2026-11-30 21:00:01');
        $this->seVe($ficha)->assertNoContent();

        $this->assertSame(0, Visita::count());
    }

    public function test_de_donde_llegan(): void
    {
        $casos = [
            // [dirección, navegador, sitio de antes] => [origen, sitio, anuncio]
            'buscó en Google' => [['/', self::ANDROID, 'https://www.google.com/'], ['google', null, false]],
            'Google de Bolivia' => [['/', self::ANDROID, 'https://www.google.com.bo/'], ['google', null, false]],
            'la app de Google' => [['/', self::ANDROID, 'android-app://com.google.android.googlequicksearchbox/'], ['google', null, false]],
            'la ficha de Google Maps' => [['/', self::ANDROID, 'android-app://com.google.android.apps.maps/'], ['maps', null, false]],
            'el navegador de TikTok' => [['/', self::TIKTOK, null], ['tiktok', null, false]],
            'el anuncio de TikTok' => [['/?ttclid=E.C.P.abc123', self::TIKTOK, null], ['tiktok', null, true]],
            'el enlace del anuncio con utm' => [['/?utm_source=tiktok&utm_medium=anuncio', self::TIKTOK, null], ['tiktok', null, true]],
            'TikTok en la computadora' => [['/', self::WINDOWS, 'https://www.tiktok.com/'], ['tiktok', null, false]],
            'Instagram' => [['/', self::INSTAGRAM, null], ['instagram', null, false]],
            'Facebook (fbclid)' => [['/?fbclid=IwAR0abc', self::ANDROID, null], ['facebook', null, false]],
            'Facebook en la web' => [['/', self::WINDOWS, 'https://l.facebook.com/'], ['facebook', null, false]],
            'un enlace en WhatsApp' => [['/', self::ANDROID, 'android-app://com.whatsapp/'], ['whatsapp', null, false]],
            'WhatsApp Business' => [['/', self::ANDROID, 'android-app://com.whatsapp.w4b/'], ['whatsapp', null, false]],
            'WhatsApp Web' => [['/', self::WINDOWS, 'https://web.whatsapp.com/'], ['whatsapp', null, false]],
            'un anuncio de Google' => [['/?gclid=Cj0KCQ', self::WINDOWS, null], ['google', null, true]],
            'otro sitio' => [['/', self::WINDOWS, 'https://www.blog-de-ejemplo.com/una-nota?x=1'], ['otro', 'blog-de-ejemplo.com', false]],
            'un volante con su QR' => [['/?utm_source=Volante%20Feria', self::ANDROID, null], ['otro', 'volante_feria', false]],
            'ChatGPT' => [['/?utm_source=chatgpt.com', self::WINDOWS, null], ['otro', 'chatgpt.com', false]],
            'Gmail en Android' => [['/', self::ANDROID, 'android-app://com.google.android.gm/'], ['otro', 'Gmail', false]],
            'un QR de la tablet del mostrador' => [['/vendedores?utm_source=mostrador', self::ANDROID, null], ['mostrador', null, false]],
            'escribió la dirección' => [['/', self::ANDROID, null], ['directo', null, false]],
            'ya estaba en el sitio' => [['/tarifas', self::ANDROID, 'http://localhost/'], ['interno', null, false]],
        ];

        foreach ($casos as $caso => [[$url, $agente, $antes], [$origen, $sitio, $anuncio]]) {
            $visita = $this->visitar($url, $agente, $antes);
            $this->assertSame([$origen, $sitio, $anuncio], [$visita->origen, $visita->sitio, $visita->anuncio], $caso);
        }
    }

    public function test_que_equipo(): void
    {
        $this->assertSame('celular', VisitasSitio::dispositivo(self::ANDROID));
        $this->assertSame('celular', VisitasSitio::dispositivo(self::TIKTOK));
        $this->assertSame('celular', VisitasSitio::dispositivo('Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1'));
        $this->assertSame('tableta', VisitasSitio::dispositivo(self::TABLETA));
        $this->assertSame('tableta', VisitasSitio::dispositivo('Mozilla/5.0 (iPad; CPU OS 12_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/12.1 Mobile/15E148 Safari/604.1'));
        $this->assertSame('computadora', VisitasSitio::dispositivo(self::WINDOWS));
    }

    public function test_los_robots_no_cuentan_y_un_celular_cubot_si(): void
    {
        $robots = [
            'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
            'WhatsApp/2.23.20.0 A',
            'TelegramBot (like TwitterBot)',
            'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/131.0.0.0 Safari/537.36',
            'Mozilla/5.0 (Linux; Android 11; moto g power (2022)) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 Chrome-Lighthouse',
            'Better Uptime Bot Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
            'curl/8.5.0',
            'python-requests/2.31.0',
            '',
        ];

        foreach ($robots as $robot) {
            $this->assertTrue(VisitasSitio::esRobot($robot), "No lo reconoció: {$robot}");
            // A un robot ni se le pone el contador
            $this->assertNull($this->fichaDe($this->abrir('/', $robot)), "Le puso el contador a: {$robot}");
        }

        // Y si alguien le copió la ficha de una página, tampoco cuenta
        $ficha = $this->fichaDe($this->abrir('/'));
        $this->seVe($ficha, 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)')->assertNoContent();
        $this->assertSame(0, Visita::count());

        $this->assertFalse(VisitasSitio::esRobot(self::CUBOT));
        $this->assertFalse(VisitasSitio::esRobot(self::TIKTOK));
        $this->assertFalse(VisitasSitio::esRobot(self::INSTAGRAM));
        $this->assertSame('celular', $this->visitar('/', self::CUBOT)->dispositivo);
    }

    public function test_el_personal_con_la_sesion_del_panel_no_cuenta(): void
    {
        $ficha = $this->fichaDe($this->abrir('/'));
        $this->actingAs($this->usuario('cajero'));

        $this->assertNull($this->fichaDe($this->abrir('/tarifas')));
        // Ni con una ficha de antes de entrar al panel
        $this->seVe($ficha)->assertNoContent();

        $this->assertSame(0, Visita::count());
    }

    public function test_en_la_demo_no_cuenta(): void
    {
        config(['encarbox.demo' => true]);

        $this->assertNull($this->fichaDe($this->abrir('/')));
        $this->assertSame(0, Visita::count());
    }

    public function test_que_paginas_se_cuentan(): void
    {
        // El seguimiento de un paquete y la página de un vendedor cuentan sin su número ni su enlace
        $paquete = $this->paquete();
        $this->assertSame('seguimiento.paquete', $this->visitar('/seguimiento/' . $paquete->codigo)->pagina);
        $this->assertSame('seguimiento', $this->visitar('/seguimiento')->pagina);

        $vendedor = Vendedor::anotar('+59170000099', 'Tienda Sol');
        $this->assertSame('vendedor', $this->visitar('/v/' . $vendedor->enlace)->pagina);
        $this->assertStringNotContainsString($vendedor->enlace, json_encode(Visita::query()->toBase()->get()));
        $this->assertStringNotContainsString($paquete->codigo, json_encode(Visita::query()->toBase()->get()));

        // Un enlace de vendedor que no existe (404), lo que no es una página y lo que no es del sitio: sin contador
        $this->assertNull($this->fichaDe($this->abrir('/v/AAAAAAAAAAAAAAAAAAAA')->assertNotFound()));
        $this->assertNull($this->fichaDe($this->abrir('/robots.txt')));
        $this->assertNull($this->fichaDe($this->abrir('/admin/login')));
        // Con HEAD (lo que usan los monitores) tampoco
        $this->assertNull($this->fichaDe($this->call('HEAD', '/', [], [], [], ['HTTP_USER_AGENT' => self::ANDROID])));
    }

    public function test_la_misma_persona_es_la_misma_ese_dia_y_otra_al_siguiente(): void
    {
        Carbon::setTestNow('2026-11-30 09:00:00');
        $primera = $this->visitar('/');
        $otraPagina = $this->visitar('/tarifas');
        $otraPersona = $this->visitar('/', self::ANDROID, null, '198.51.100.7');

        $this->assertSame($primera->visitante, $otraPagina->visitante);
        $this->assertNotSame($primera->visitante, $otraPersona->visitante);

        // Al día siguiente, la misma persona tiene otro código: no se la puede seguir de un día a otro
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->assertNotSame($primera->visitante, $this->visitar('/')->visitante);
    }

    public function test_lo_de_mas_de_un_ano_se_borra(): void
    {
        Carbon::setTestNow('2025-11-29 10:00:00');
        $this->visitar('/');
        Carbon::setTestNow('2025-12-01 10:00:00');
        $this->visitar('/');
        Carbon::setTestNow('2026-11-30 10:00:00');

        $this->assertSame(1, VisitasSitio::olvidarViejas());
        $this->assertSame(['2025-12-01'], Visita::query()->pluck('fecha')->map->toDateString()->all());
    }

    public function test_la_politica_de_privacidad_lo_cuenta(): void
    {
        $this->get('/privacidad')->assertOk()->assertSee('Al visitar este sitio');
    }

    // ── La pantalla del panel ───────────────────────────────────────────────────────────────────────────────────────

    /** Una página vista, como la deja el contador. */
    private function vista(string $fecha, string $visitante, string $pagina = 'inicio', string $origen = 'directo', array $mas = []): void
    {
        static $n = 0;

        DB::table('visitas')->insert($mas + [
            'fecha' => $fecha,
            'pagina' => $pagina,
            'origen' => $origen,
            'anuncio' => false,
            'sitio' => null,
            'dispositivo' => 'celular',
            'visitante' => str_pad($visitante, 16, '0'),
            'ficha' => str_pad((string) ++$n, 16, 'f', STR_PAD_LEFT),
            'created_at' => $fecha . ' 10:00:00',
        ]);
    }

    /** Siete personas en dos días, de varios lados y en varios equipos. */
    private function unasVisitas(): void
    {
        // El 29: Ana llega por el anuncio de TikTok y mira dos páginas más; Beto, desde Google en la computadora
        $this->vista('2026-11-29', 'a', 'inicio', 'tiktok', ['anuncio' => true]);
        $this->vista('2026-11-29', 'a', 'tarifas', VisitasSitio::INTERNO);
        $this->vista('2026-11-29', 'a', 'como-llegar', VisitasSitio::INTERNO);
        $this->vista('2026-11-29', 'b', 'inicio', 'google', ['dispositivo' => 'computadora']);
        // El 30: Ana vuelve directo; Carla abre su página de vendedora desde WhatsApp; Dani llega desde ChatGPT en una
        // tableta; Eva abre el seguimiento de su paquete; Fede llega desde TikTok, sin el anuncio
        $this->vista('2026-11-30', 'a', 'inicio', 'directo');
        $this->vista('2026-11-30', 'c', 'vendedor', 'whatsapp');
        $this->vista('2026-11-30', 'd', 'inicio', 'otro', ['sitio' => 'chatgpt.com', 'dispositivo' => 'tableta']);
        $this->vista('2026-11-30', 'e', 'seguimiento.paquete', 'directo');
        $this->vista('2026-11-30', 'f', 'inicio', 'tiktok');
    }

    public function test_los_numeros_del_periodo(): void
    {
        Carbon::setTestNow('2026-11-30 12:00:00');
        $this->unasVisitas();
        $desde = Carbon::parse('2026-11-28');
        $hasta = Carbon::parse('2026-11-30');

        $this->assertSame([
            'personas' => 7,
            'visitas' => 7,
            'paginas' => 9,
            'equipos' => ['celular' => 5, 'computadora' => 1, 'tableta' => 1],
        ], VisitasSitio::resumen($desde, $hasta));

        $this->assertSame([
            '2026-11-28' => ['personas' => 0, 'visitas' => 0, 'paginas' => 0],
            '2026-11-29' => ['personas' => 2, 'visitas' => 2, 'paginas' => 4],
            '2026-11-30' => ['personas' => 5, 'visitas' => 5, 'paginas' => 5],
        ], VisitasSitio::porDia($desde, $hasta)->all());

        $origen = VisitasSitio::porOrigen($desde, $hasta);
        $this->assertSame(7, $origen['total']);
        // De la que más trajo a la que menos; a igual cantidad, en el orden de siempre
        $this->assertSame(
            [['tiktok', 2, 2, 1], ['directo', 2, 2, 0], ['whatsapp', 1, 1, 0], ['google', 1, 1, 0], ['otro', 1, 1, 0]],
            $origen['filas']->map(fn (array $f): array => [$f['origen'], $f['personas'], $f['visitas'], $f['anuncio']])->all(),
        );
        $this->assertSame([['sitio' => 'chatgpt.com', 'visitas' => 1]], $origen['otros']->all());

        $this->assertSame(
            [['inicio', 5, 5], ['tarifas', 1, 1], ['como-llegar', 1, 1], ['seguimiento.paquete', 1, 1], ['vendedor', 1, 1]],
            VisitasSitio::porPagina($desde, $hasta)->map(fn (array $f): array => [$f['pagina'], $f['vistas'], $f['personas']])->all(),
        );

        $this->assertSame('2026-11-29', VisitasSitio::desde()->toDateString());
    }

    public function test_hora_por_hora_en_un_solo_dia(): void
    {
        $this->vista('2026-11-30', 'a', 'inicio', 'tiktok', ['created_at' => '2026-11-30 09:15:00']);
        $this->vista('2026-11-30', 'a', 'tarifas', VisitasSitio::INTERNO, ['created_at' => '2026-11-30 09:40:00']);
        $this->vista('2026-11-30', 'b', 'inicio', 'google', ['created_at' => '2026-11-30 21:05:00']);

        $horas = VisitasSitio::porHora(Carbon::parse('2026-11-30'));

        $this->assertCount(24, $horas);
        $this->assertSame(['personas' => 1, 'visitas' => 1], $horas[9]);
        $this->assertSame(['personas' => 1, 'visitas' => 1], $horas[21]);
        $this->assertSame(['personas' => 0, 'visitas' => 0], $horas[14]);
    }

    public function test_cada_parte_de_la_pantalla(): void
    {
        Carbon::setTestNow('2026-11-30 12:00:00');
        $this->unasVisitas();
        $this->actingAs($this->usuario('admin'));
        $filtros = ['filters' => ['periodo' => 'rango', 'desde' => '2026-11-28', 'hasta' => '2026-11-30']];

        Livewire::test(ResumenVisitas::class, $filtros)
            ->assertSee([
                'Visitas · 28/11/2026 al 30/11/2026',
                // Antes del 29 no se contaba: no hay con qué comparar
                'Se cuentan desde el 29 de noviembre',
                'Veces que entraron al sitio',
                '1,3 por visita',
                '71%',
                'Computadora 14% · Tableta 14%',
            ]);

        $grafico = Livewire::test(VisitasPorDiaChart::class, $filtros)
            ->assertSee(['Personas por día', 'Cada persona cuenta una vez por día. Se cuentan desde el 29 de noviembre.'])
            ->instance();
        // Desde el primer día contado: el 28, en cero, parecería un día sin nadie
        $datos = (fn () => $this->getData())->call($grafico);
        $this->assertSame(['29/11', '30/11'], $datos['labels']);
        $this->assertSame([2, 5], $datos['datasets'][0]['data']);

        $porHora = Livewire::test(VisitasPorDiaChart::class, ['filters' => ['periodo' => 'hoy']])
            ->assertSee('Personas por hora')
            ->instance();
        $this->assertCount(24, (fn () => $this->getData())->call($porHora)['labels']);

        Livewire::test(DeDondeVienen::class, $filtros)
            ->assertSeeInOrder(['TikTok', '1 por un anuncio', '2', '2', '29%', 'Directo', 'WhatsApp', 'Google', 'Otros sitios', 'chatgpt.com (1)']);

        Livewire::test(PaginasMasVistas::class, $filtros)
            ->assertSeeInOrder(['Inicio', '5', '5', 'Tarifas', 'Cómo llegar', 'Seguimiento de un paquete', 'Página de un vendedor']);

        // Un período sin visitas
        $vacio = ['filters' => ['periodo' => 'rango', 'desde' => '2026-11-01', 'hasta' => '2026-11-05']];
        Livewire::test(DeDondeVienen::class, $vacio)->assertSee('Sin visitas en este período.');
        Livewire::test(PaginasMasVistas::class, $vacio)->assertSee('Sin visitas en este período.');

        // Con todo el período contado, se compara con el anterior
        Livewire::test(ResumenVisitas::class, ['filters' => ['periodo' => 'hoy']])
            ->assertSee(['5', '+150% vs. período anterior']);
    }

    public function test_el_administrador_la_abre(): void
    {
        $this->actingAs($this->usuario('admin'));

        $this->get('/admin/visitas-del-sitio')->assertOk()->assertSee(['Visitas del sitio', 'Período', 'Sin cookies ni datos de las personas.']);
    }

    public function test_caja_no_la_ve(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $this->get('/admin/visitas-del-sitio')->assertForbidden();
        $this->get('/admin')->assertOk()->assertDontSee('Visitas del sitio');
    }

    public function test_el_repartidor_no_la_ve(): void
    {
        $this->actingAs($this->usuario('repartidor'));

        $this->get('/admin/visitas-del-sitio')->assertForbidden();
    }
}
