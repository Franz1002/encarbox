<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Visita;
use App\Support\Demo;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * El contador de visitas del sitio (30 de noviembre, a pedido de Franz: «¿cómo puedo saber cuánta gente visitó mi
 * sitio?», sobre todo para medir un anuncio de TikTok). Es propio, sin Google Analytics ni otro servicio de afuera.
 *
 * Cómo cuenta:
 * - Al servir una página del sitio (PAGINAS), ContarVisitas le agrega un guion corto (public/js/visitas-sitio.js) con
 *   una ficha cifrada: qué página es y de dónde llegó (el sitio de antes, la marca de un anuncio o utm_source).
 * - El guion la devuelve (POST /visita) recién cuando la página se ve en la pantalla. Así no cuentan los robots que no
 *   ejecutan guiones ni las páginas que el navegador, TikTok o Google cargan por adelantado y nadie abre. Cada ficha
 *   cuenta una vez, y vale unas horas.
 * - No cuentan: los robots (por lo que dice su navegador), el personal con la sesión del panel abierta y la demo.
 *
 * Sin cookies y sin datos de la persona: no se guarda su conexión (IP) ni su navegador. Para no contar dos veces a la
 * misma persona en un día se guarda un código hecho con su conexión, su navegador, una clave al azar que cambia cada
 * día y la clave del sistema: el mismo ese día, otro al siguiente, y no se puede volver atrás para saber quién era.
 * Varias personas con la misma conexión y el mismo navegador (pasa con los datos del celular) cuentan como una:
 * «Personas» es aproximado.
 *
 * Una «visita» es entrar al sitio desde afuera; andar dentro del sitio suma páginas vistas, no visitas. Lo de más de
 * un año se borra solo, de a poco, como el registro de accesos.
 */
final class VisitasSitio
{
    /** Las páginas que se cuentan: el nombre de su ruta => cómo se llama en el panel. */
    public const PAGINAS = [
        'inicio' => 'Inicio',
        'servicios' => 'Servicios',
        'vendedores' => 'Para vendedores',
        'quillacollo' => 'Quillacollo, muy pronto',
        'como-funciona' => 'Cómo funciona',
        'tarifas' => 'Tarifas',
        'como-llegar' => 'Cómo llegar',
        'seguimiento' => 'Seguir mi paquete',
        'seguimiento.paquete' => 'Seguimiento de un paquete',
        'vendedor' => 'Página de un vendedor',
        'privacidad' => 'Privacidad',
        'terminos' => 'Términos',
    ];

    /** De dónde llegan => cómo se dice en el panel. */
    public const ORIGENES = [
        'tiktok' => 'TikTok',
        'facebook' => 'Facebook',
        'instagram' => 'Instagram',
        'whatsapp' => 'WhatsApp',
        'google' => 'Google',
        'maps' => 'Google Maps',
        'youtube' => 'YouTube',
        // Los QR de la tablet del mostrador (App\Services\PantallaMostrador)
        'mostrador' => 'Tablet del mostrador',
        'otro' => 'Otros sitios',
        'directo' => 'Directo',
    ];

    /** Ya estaba en el sitio: es una página vista más, no una visita nueva. */
    public const INTERNO = 'interno';

    /** Lo de más de un año se borra. */
    public const DIAS = 365;

    /** Una ficha vale este tiempo: una pestaña que se abre ahora y se mira después. */
    public const HORAS_FICHA = 12;

    /** El ajuste con la clave al azar del día (para el código de cada persona). */
    private const AJUSTE_CLAVE = 'visitas.clave_del_dia';

    /** Lo que dice utm_source => de dónde es. Otra cosa («volante», «chatgpt.com») va como «otro», con su texto. */
    private const FUENTES = [
        'tiktok' => 'tiktok', 'tik_tok' => 'tiktok', 'tik-tok' => 'tiktok', 'tt' => 'tiktok',
        'facebook' => 'facebook', 'fb' => 'facebook', 'meta' => 'facebook', 'messenger' => 'facebook',
        'instagram' => 'instagram', 'ig' => 'instagram',
        'whatsapp' => 'whatsapp', 'wa' => 'whatsapp', 'whatsapp_business' => 'whatsapp',
        'google' => 'google',
        'google_maps' => 'maps', 'googlemaps' => 'maps', 'maps' => 'maps', 'gmb' => 'maps', 'gbp' => 'maps',
        'youtube' => 'youtube', 'yt' => 'youtube',
        'mostrador' => 'mostrador',
    ];

    /** Lo que dice utm_medium cuando es un anuncio pagado. */
    private const MEDIOS_PAGADOS = ['anuncio', 'anuncios', 'pagado', 'pago', 'cpc', 'ppc', 'paid', 'paid_social', 'paidsocial', 'ads', 'ad'];

    /** Los sitios de cada red: el sitio o uno de sus subdominios (l.facebook.com, vm.tiktok.com). */
    private const SITIOS = [
        'tiktok.com' => 'tiktok', 'tiktokv.com' => 'tiktok',
        'facebook.com' => 'facebook', 'fb.com' => 'facebook', 'fb.me' => 'facebook', 'messenger.com' => 'facebook',
        'instagram.com' => 'instagram',
        'whatsapp.com' => 'whatsapp', 'wa.me' => 'whatsapp',
        'youtube.com' => 'youtube', 'youtu.be' => 'youtube',
        'googleadservices.com' => 'google', 'googlesyndication.com' => 'google',
    ];

    /** Un enlace que se abre desde una app de Android llega con «android-app://com.whatsapp/» como sitio de antes. */
    private const APPS = [
        'com.zhiliaoapp.musically' => 'tiktok', 'com.zhiliaoapp.musically.go' => 'tiktok', 'com.ss.android.ugc.trill' => 'tiktok',
        'com.facebook.katana' => 'facebook', 'com.facebook.lite' => 'facebook', 'com.facebook.orca' => 'facebook', 'com.facebook.mlite' => 'facebook',
        'com.instagram.android' => 'instagram', 'com.instagram.lite' => 'instagram',
        'com.whatsapp' => 'whatsapp', 'com.whatsapp.w4b' => 'whatsapp',
        'com.google.android.googlequicksearchbox' => 'google',
        'com.google.android.apps.maps' => 'maps',
        'com.google.android.youtube' => 'youtube',
    ];

    /** Otras apps de Android, con el nombre que se entiende. */
    private const OTRAS_APPS = [
        'com.google.android.gm' => 'Gmail',
        'org.telegram.messenger' => 'Telegram',
        'com.twitter.android' => 'X (Twitter)',
    ];

    /**
     * Los robots, por lo que dice su navegador: buscadores, vistas previas de enlaces (WhatsApp, Facebook, Telegram),
     * revisores de páginas y programas. Sin «bot» suelto: un celular CUBOT lo dice en su nombre.
     */
    private const ROBOTS = '~bot/|bot;|bot\)|\bbot\b|bot-|crawl|spider|slurp|\+https?://|facebookexternalhit|facebookcatalog|meta-externalagent'
        . '|whatsapp/|telegrambot|skypeuripreview|bytespider|headless|lighthouse|pagespeed|google-inspectiontool|googleother'
        . '|apis-google|adsbot|mediapartners|feedfetcher|uptime|python|curl/|wget/|go-http|okhttp|dalvik|java/|axios'
        . '|node-fetch|guzzle|libwww|scrapy|httpclient|preview~i';

    // ── Al servir la página ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * ¿Esta respuesta es una página del sitio que se cuenta? Solo una página de PAGINAS que salió bien (no un 404, como
     * el enlace de un vendedor que no existe), pedida con GET, y no para el personal, un robot ni la demo.
     */
    public static function seCuenta(Request $request, Response $respuesta): bool
    {
        return $request->isMethod('GET')
            && $respuesta->getStatusCode() === 200
            && isset(self::PAGINAS[(string) $request->route()?->getName()])
            && str_starts_with(strtolower((string) $respuesta->headers->get('Content-Type')), 'text/html')
            && ! Demo::activo()
            && ! auth()->check()
            && ! self::esRobot($request->userAgent());
    }

    /** La ficha que la página devuelve al verse: la página y de dónde llegó, cifrada con la clave del sistema. */
    public static function ficha(Request $request): string
    {
        [$origen, $sitio, $anuncio] = self::origen($request);

        return Crypt::encryptString((string) json_encode([
            'p' => $request->route()?->getName(),
            'o' => $origen,
            's' => $sitio,
            'a' => $anuncio,
            't' => now()->getTimestamp(),
            'n' => Str::random(16),
        ]));
    }

    /**
     * De dónde llegó: [origen, sitio (con «otro»), si fue por un anuncio]. En orden: lo que dice el enlace (utm_source,
     * o la marca de un anuncio de TikTok o de Google), el sitio de antes (el navegador lo dice: solo el sitio, sin la
     * dirección completa) y, sin nada de eso, el navegador de la app (TikTok, Instagram y Facebook abren los enlaces
     * dentro de la app, y lo dicen). Si no, «directo»: escribieron la dirección, la tenían guardada, un QR o un enlace
     * de una app que no dice de dónde viene.
     *
     * @return array{0: string, 1: ?string, 2: bool}
     */
    public static function origen(Request $request): array
    {
        // Con all(): get() falla si alguien manda una lista (?utm_source[]=…)
        $query = $request->query->all();
        $agente = (string) $request->userAgent();
        $deTikTok = isset($query['ttclid']);
        $deGoogle = isset($query['gclid']) || isset($query['gbraid']) || isset($query['wbraid']);
        $anuncio = $deTikTok || $deGoogle
            || in_array(self::limpiar($query['utm_medium'] ?? null), self::MEDIOS_PAGADOS, true);

        $fuente = self::limpiar($query['utm_source'] ?? null);
        if ($fuente !== null) {
            return isset(self::FUENTES[$fuente]) ? [self::FUENTES[$fuente], null, $anuncio] : ['otro', $fuente, $anuncio];
        }

        if ($deTikTok) {
            return ['tiktok', null, true];
        }

        if ($deGoogle) {
            return ['google', null, true];
        }

        $antes = self::sitioDeAntes((string) $request->headers->get('referer'));
        if ($antes !== null) {
            [$esquema, $host] = $antes;

            if ($esquema !== 'android-app' && self::esEsteSitio($host, $request)) {
                return [self::INTERNO, null, $anuncio];
            }

            [$origen, $sitio] = self::porElSitioDeAntes($esquema, $host);

            return [$origen, $sitio, $anuncio];
        }

        // Facebook e Instagram agregan fbclid a los enlaces que salen de ahí, con anuncio o sin él
        if (isset($query['fbclid'])) {
            return [str_contains($agente, 'Instagram') ? 'instagram' : 'facebook', null, $anuncio];
        }

        $app = self::appDelNavegador($agente);

        return [$app ?? 'directo', null, $anuncio];
    }

    // ── Al verse la página ──────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Anota la página que se vio, con la ficha que devolvió el guion. Devuelve si la anotó. Nunca frena nada: si algo
     * falla, lo reporta y sigue.
     */
    public static function anotar(Request $request): bool
    {
        try {
            if (Demo::activo() || auth()->check() || self::esRobot($request->userAgent())) {
                return false;
            }

            $ficha = self::leerFicha($request->input('ficha'));
            if ($ficha === null) {
                return false;
            }

            // Volvió a cargar la página, o volvió a ella con «Atrás» (lo dice el guion): no entró de nuevo al sitio, es
            // una página vista más. El seguimiento de un paquete se recarga solo cuando cambia el estado
            if ($request->input('vuelta') === '1') {
                $ficha['o'] = self::INTERNO;
                $ficha['s'] = null;
            }

            $ahora = now();
            $nuevas = Visita::query()->insertOrIgnore([
                'fecha' => $ahora->toDateString(),
                'pagina' => $ficha['p'],
                'origen' => $ficha['o'],
                'anuncio' => $ficha['a'],
                'sitio' => $ficha['s'],
                'dispositivo' => self::dispositivo($request->userAgent()),
                'visitante' => self::visitante($request),
                'ficha' => $ficha['n'],
                'created_at' => $ahora,
            ]);

            // Lo de más de un año se borra de a poco, sin una tarea programada
            if ($nuevas > 0 && random_int(1, 200) === 1) {
                self::olvidarViejas();
            }

            return $nuevas > 0;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** celular, computadora o tableta, por lo que dice el navegador. */
    public static function dispositivo(?string $agente): string
    {
        $agente = (string) $agente;

        return match (true) {
            // Un Android sin «Mobile» es una tableta; un iPad nuevo dice ser una Mac y cuenta como computadora
            str_contains($agente, 'iPad') || str_contains($agente, 'Tablet')
                || (str_contains($agente, 'Android') && ! str_contains($agente, 'Mobile')) => 'tableta',
            (bool) preg_match('/Mobi|iPhone|iPod|Android|Windows Phone/i', $agente) => 'celular',
            default => 'computadora',
        };
    }

    public static function esRobot(?string $agente): bool
    {
        $agente = trim((string) $agente);

        return $agente === '' || (bool) preg_match(self::ROBOTS, $agente);
    }

    public static function olvidarViejas(): int
    {
        return Visita::query()->where('fecha', '<', today()->subDays(self::DIAS)->toDateString())->delete();
    }

    // ── Para el panel ───────────────────────────────────────────────────────────────────────────────────────────────

    /** El primer día con visitas contadas (null si todavía no hay ninguna). */
    public static function desde(): ?Carbon
    {
        $primera = DB::table('visitas')->min('fecha');

        return $primera !== null ? Carbon::parse($primera)->startOfDay() : null;
    }

    /**
     * Personas, visitas y páginas vistas de un período, y las personas por equipo. Las personas se cuentan por día y se
     * suman: alguien que vino dos días cuenta dos veces.
     *
     * @return array{personas: int, visitas: int, paginas: int, equipos: array<string, int>}
     */
    public static function resumen(Carbon $desde, Carbon $hasta): array
    {
        $equipos = self::delPeriodo($desde, $hasta)
            ->selectRaw('dispositivo, fecha, count(distinct visitante) as n')
            ->groupBy('dispositivo', 'fecha')
            ->get()
            ->groupBy('dispositivo')
            ->map(fn (Collection $dias): int => (int) $dias->sum('n'));

        return [
            'personas' => (int) self::delPeriodo($desde, $hasta)
                ->selectRaw('fecha, count(distinct visitante) as n')
                ->groupBy('fecha')
                ->get()
                ->sum('n'),
            'visitas' => self::delPeriodo($desde, $hasta)->where('origen', '<>', self::INTERNO)->count(),
            'paginas' => self::delPeriodo($desde, $hasta)->count(),
            'equipos' => [
                'celular' => (int) $equipos->get('celular', 0),
                'computadora' => (int) $equipos->get('computadora', 0),
                'tableta' => (int) $equipos->get('tableta', 0),
            ],
        ];
    }

    /**
     * Día por día (los días sin nada, en cero): fecha (Y-m-d) => personas, visitas y páginas vistas.
     *
     * @return Collection<string, array{personas: int, visitas: int, paginas: int}>
     */
    public static function porDia(Carbon $desde, Carbon $hasta): Collection
    {
        $filas = self::delPeriodo($desde, $hasta)
            ->selectRaw('fecha, count(distinct visitante) as personas, count(*) as paginas, sum(case when origen <> ? then 1 else 0 end) as visitas', [self::INTERNO])
            ->groupBy('fecha')
            ->get()
            ->keyBy(fn (object $fila): string => substr((string) $fila->fecha, 0, 10));

        $dias = collect();
        for ($dia = $desde->copy()->startOfDay(); $dia->lte($hasta); $dia->addDay()) {
            $fila = $filas->get($dia->toDateString());
            $dias->put($dia->toDateString(), [
                'personas' => (int) ($fila->personas ?? 0),
                'visitas' => (int) ($fila->visitas ?? 0),
                'paginas' => (int) ($fila->paginas ?? 0),
            ]);
        }

        return $dias;
    }

    /**
     * Hora por hora de un día (de 0 a 23): personas y visitas. Para «Hoy» y «Ayer», donde un gráfico por día sería una
     * sola barra.
     *
     * @return Collection<int, array{personas: int, visitas: int}>
     */
    public static function porHora(Carbon $dia): Collection
    {
        $filas = DB::table('visitas')
            ->where('fecha', $dia->toDateString())
            ->get(['created_at', 'origen', 'visitante'])
            ->groupBy(fn (object $fila): int => (int) Carbon::parse($fila->created_at)->format('G'));

        return collect(range(0, 23))->mapWithKeys(fn (int $hora): array => [$hora => [
            'personas' => $filas->get($hora, collect())->pluck('visitante')->unique()->count(),
            'visitas' => $filas->get($hora, collect())->where('origen', '<>', self::INTERNO)->count(),
        ]]);
    }

    /**
     * De dónde vienen: por origen, las personas, las visitas (y cuántas por un anuncio) y qué parte del total son, de
     * la que más trajo a la que menos; y con «otros sitios», cuáles.
     *
     * @return array{filas: Collection<int, array<string, mixed>>, otros: Collection<int, array{sitio: string, visitas: int}>, total: int}
     */
    public static function porOrigen(Carbon $desde, Carbon $hasta): array
    {
        $visitas = self::delPeriodo($desde, $hasta)
            ->where('origen', '<>', self::INTERNO)
            ->selectRaw('origen, count(*) as visitas, sum(case when anuncio = 1 then 1 else 0 end) as anuncio')
            ->groupBy('origen')
            ->get()
            ->keyBy('origen');

        $personas = self::delPeriodo($desde, $hasta)
            ->where('origen', '<>', self::INTERNO)
            ->selectRaw('origen, fecha, count(distinct visitante) as n')
            ->groupBy('origen', 'fecha')
            ->get()
            ->groupBy('origen')
            ->map(fn (Collection $dias): int => (int) $dias->sum('n'));

        $total = (int) $visitas->sum('visitas');
        $orden = array_flip(array_keys(self::ORIGENES));

        $filas = $visitas
            ->filter(fn (object $fila): bool => isset(self::ORIGENES[$fila->origen]))
            ->map(fn (object $fila): array => [
                'origen' => $fila->origen,
                'etiqueta' => self::ORIGENES[$fila->origen],
                'personas' => (int) $personas->get($fila->origen, 0),
                'visitas' => (int) $fila->visitas,
                'anuncio' => (int) $fila->anuncio,
                'parte' => $total > 0 ? (int) $fila->visitas / $total : 0,
            ])
            ->sort(fn (array $a, array $b): int => [$b['visitas'], $orden[$a['origen']]] <=> [$a['visitas'], $orden[$b['origen']]])
            ->values();

        $otros = self::delPeriodo($desde, $hasta)
            ->where('origen', 'otro')
            ->whereNotNull('sitio')
            ->selectRaw('sitio, count(*) as visitas')
            ->groupBy('sitio')
            ->orderByDesc('visitas')
            ->orderBy('sitio')
            ->limit(8)
            ->get()
            ->map(fn (object $fila): array => ['sitio' => (string) $fila->sitio, 'visitas' => (int) $fila->visitas]);

        return ['filas' => $filas, 'otros' => $otros, 'total' => $total];
    }

    /**
     * Las páginas más vistas: por página, las veces que se vio y por cuántas personas (por día), de la más vista a la
     * menos.
     *
     * @return Collection<int, array{pagina: string, etiqueta: string, vistas: int, personas: int, parte: float}>
     */
    public static function porPagina(Carbon $desde, Carbon $hasta): Collection
    {
        $vistas = self::delPeriodo($desde, $hasta)
            ->selectRaw('pagina, count(*) as vistas')
            ->groupBy('pagina')
            ->get();

        $personas = self::delPeriodo($desde, $hasta)
            ->selectRaw('pagina, fecha, count(distinct visitante) as n')
            ->groupBy('pagina', 'fecha')
            ->get()
            ->groupBy('pagina')
            ->map(fn (Collection $dias): int => (int) $dias->sum('n'));

        $total = (int) $vistas->sum('vistas');
        $orden = array_flip(array_keys(self::PAGINAS));

        return $vistas
            ->map(fn (object $fila): array => [
                'pagina' => (string) $fila->pagina,
                'etiqueta' => self::PAGINAS[$fila->pagina] ?? (string) $fila->pagina,
                'vistas' => (int) $fila->vistas,
                'personas' => (int) $personas->get($fila->pagina, 0),
                'parte' => $total > 0 ? (int) $fila->vistas / $total : 0,
            ])
            ->sort(fn (array $a, array $b): int => [$b['vistas'], $orden[$a['pagina']] ?? 99] <=> [$a['vistas'], $orden[$b['pagina']] ?? 99])
            ->values();
    }

    // ── Por dentro ──────────────────────────────────────────────────────────────────────────────────────────────────

    private static function delPeriodo(Carbon $desde, Carbon $hasta): Builder
    {
        return DB::table('visitas')->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()]);
    }

    /** La ficha que devolvió la página, si es de aquí, está entera y sigue valiendo. */
    private static function leerFicha(mixed $ficha): ?array
    {
        if (! is_string($ficha) || $ficha === '' || strlen($ficha) > 2000) {
            return null;
        }

        try {
            $datos = json_decode(Crypt::decryptString($ficha), true);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($datos)) {
            return null;
        }

        $edad = now()->getTimestamp() - (int) ($datos['t'] ?? 0);
        $origen = $datos['o'] ?? null;
        $sitio = $datos['s'] ?? null;

        $vale = is_string($datos['p'] ?? null) && isset(self::PAGINAS[$datos['p']])
            && is_string($origen) && (isset(self::ORIGENES[$origen]) || $origen === self::INTERNO)
            && is_string($datos['n'] ?? null) && preg_match('/^[A-Za-z0-9]{16}$/', $datos['n']) === 1
            && $edad >= -300 && $edad <= self::HORAS_FICHA * 3600;

        if (! $vale) {
            return null;
        }

        return [
            'p' => $datos['p'],
            'o' => $origen,
            's' => $origen === 'otro' && is_string($sitio) ? mb_substr($sitio, 0, 100) : null,
            'a' => (bool) ($datos['a'] ?? false),
            'n' => $datos['n'],
        ];
    }

    /**
     * El código de la persona: el mismo ese día y otro al siguiente. Con la clave del día (al azar, se cambia al
     * empezar cada día y la de ayer se pisa) y la del sistema (no va al respaldo): con lo guardado no se puede rehacer.
     */
    private static function visitante(Request $request): string
    {
        $datos = self::claveDelDia() . '|' . $request->ip() . '|' . $request->userAgent();

        return substr(hash_hmac('sha256', $datos, (string) config('app.key')), 0, 16);
    }

    private static function claveDelDia(): string
    {
        $hoy = today()->toDateString();
        $guardada = Ajuste::obtener(self::AJUSTE_CLAVE);

        if (! is_array($guardada) || ($guardada['fecha'] ?? null) !== $hoy || blank($guardada['clave'] ?? null)) {
            Ajuste::guardar(self::AJUSTE_CLAVE, ['fecha' => $hoy, 'clave' => Str::random(40)]);
            // Leída de nuevo: si dos visitas llegan juntas al empezar el día, las dos usan la que quedó guardada
            $guardada = Ajuste::obtener(self::AJUSTE_CLAVE);
        }

        return (string) $guardada['clave'];
    }

    /** utm_source y utm_medium en minúsculas, solo letras, números, «.», «_» y «-», y corto. */
    private static function limpiar(mixed $texto): ?string
    {
        if (! is_string($texto)) {
            return null;
        }

        $texto = preg_replace('/[^a-z0-9._-]/', '', str_replace(' ', '_', mb_strtolower(trim($texto))));
        $texto = mb_substr((string) $texto, 0, 60);

        return $texto !== '' ? $texto : null;
    }

    /** [esquema, sitio sin «www.»] del sitio de antes, o null si el navegador no lo dijo. */
    private static function sitioDeAntes(string $referer): ?array
    {
        $partes = parse_url(trim($referer));

        if (! is_array($partes) || blank($partes['host'] ?? null)) {
            return null;
        }

        return [strtolower((string) ($partes['scheme'] ?? '')), self::sinWww(strtolower($partes['host']))];
    }

    private static function esEsteSitio(string $host, Request $request): bool
    {
        $propios = array_filter([
            self::sinWww(strtolower($request->getHost())),
            self::sinWww(strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST))),
        ]);

        return in_array($host, $propios, true);
    }

    /** @return array{0: string, 1: ?string} */
    private static function porElSitioDeAntes(string $esquema, string $host): array
    {
        if ($esquema === 'android-app') {
            return isset(self::APPS[$host]) ? [self::APPS[$host], null] : ['otro', self::OTRAS_APPS[$host] ?? mb_substr($host, 0, 100)];
        }

        foreach (self::SITIOS as $sitio => $origen) {
            if ($host === $sitio || str_ends_with($host, '.' . $sitio)) {
                return [$origen, null];
            }
        }

        // google.com, google.com.bo, google.es…; Google Maps en la web, aparte. Otros de Google (mail.google.com), como
        // otro sitio
        if (preg_match('/^maps\.google\.[a-z]{2,3}(\.[a-z]{2})?$/', $host) === 1) {
            return ['maps', null];
        }

        if (preg_match('/^google\.[a-z]{2,3}(\.[a-z]{2})?$/', $host) === 1) {
            return ['google', null];
        }

        return ['otro', mb_substr($host, 0, 100)];
    }

    /** TikTok, Instagram y Facebook abren los enlaces en su propio navegador, que lo dice. */
    private static function appDelNavegador(string $agente): ?string
    {
        return match (true) {
            (bool) preg_match('/musical_ly|BytedanceWebview|trill_|TikTok/i', $agente) => 'tiktok',
            str_contains($agente, 'Instagram') => 'instagram',
            (bool) preg_match('/FBAN|FBAV|FB_IAB|FBIOS|FB4A/', $agente) => 'facebook',
            default => null,
        };
    }

    private static function sinWww(string $host): string
    {
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
