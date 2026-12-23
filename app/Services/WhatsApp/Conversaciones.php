<?php

namespace App\Services\WhatsApp;

use App\Services\CobroDomicilio;
use App\Jobs\MarcarLeidoWhatsapp;
use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Models\WhatsappVisto;
use App\Services\AvisoDestinatario;
use App\Support\Demo;
use App\Support\MotivoWhatsapp;
use App\Support\Telefono;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Las conversaciones del número de WhatsApp de Encarbox, para verlas en el panel como en WhatsApp Web
 * (pantalla Conversaciones). Meta no ofrece una bandeja para un número de la API: lo que se ve aquí
 * es lo que el sistema guarda en whatsapp_mensajes, lo que entra y lo que sale.
 *
 * También deja responder con texto, pero solo mientras el cliente haya escrito en las últimas
 * 24 horas: es la regla de WhatsApp, y esas respuestas no se cobran.
 */
class Conversaciones
{
    /** Horas que dura abierta la conversación desde el último mensaje del cliente. */
    public const HORAS_DE_VENTANA = 24;

    /** Cuántas conversaciones se listan de entrada (y cuántas más con «Ver más») y cuántos mensajes se muestran de cada una. */
    public const MAXIMO_EN_LISTA = 80;

    /**
     * Los filtros de arriba de la lista (5 de diciembre, a pedido de Franz): todas, las que tienen algo sin leer y las
     * que el cliente escribió alguna vez (así no se mezclan con los cientos de avisos que nadie respondió).
     */
    public const FILTROS = [
        'todos' => 'Todos',
        'sin_leer' => 'No leídos',
        'escribieron' => 'Le escribieron',
    ];

    public const MAXIMO_EN_HILO = 200;

    /** Lo más largo que se puede escribir en una respuesta. */
    public const LARGO_MAXIMO = 1000;

    /**
     * Las conversaciones, la más reciente primero. $buscar: parte del nombre o del celular. $filtro: uno de FILTROS.
     * $cuantos: hasta cuántas (la pantalla pide una más para saber si va «Ver más»).
     *
     * @return Collection<int, array{telefono: string, numero: string, nombre: ?string, perfil: ?string, texto: string, mio: bool, cuando: Carbon, sin_leer: int, abierta: bool}>
     */
    public static function lista(string $buscar = '', string $filtro = 'todos', int $cuantos = self::MAXIMO_EN_LISTA): Collection
    {
        $buscar = trim($buscar);
        $cuantos = max(1, $cuantos);

        $ultimos = WhatsappMensaje::query()
            ->selectRaw('MAX(id) as id')
            ->where('telefono', '!=', '')
            ->when($buscar !== '', function ($q) use ($buscar): void {
                $digitos = preg_replace('/\D/', '', $buscar);
                $telefonos = self::telefonosDe($buscar);

                $q->where(function ($q) use ($digitos, $telefonos): void {
                    $q->whereIn('telefono', $telefonos);

                    if ($digitos !== '') {
                        $q->orWhere('telefono', 'like', "%{$digitos}%");
                    }
                });
            })
            ->when($filtro === 'sin_leer', fn ($q) => $q->whereIn('telefono', self::conSinLeer()))
            ->when($filtro === 'escribieron', fn ($q) => $q->whereIn('telefono', self::queEscribieron()))
            ->groupBy('telefono')
            ->orderByDesc('id')
            ->limit($cuantos)
            ->pluck('id');

        // Las conversaciones fijadas van arriba y se ven siempre, aunque sean viejas (solo en la vista normal)
        if ($filtro === 'todos' && $buscar === '') {
            $faltan = WhatsappVisto::whereNotNull('fijado_at')->pluck('telefono')
                ->diff(WhatsappMensaje::whereIn('id', $ultimos)->pluck('telefono'));

            if ($faltan->isNotEmpty()) {
                $ultimos = $ultimos->concat(
                    WhatsappMensaje::selectRaw('MAX(id) as id')->whereIn('telefono', $faltan)->groupBy('telefono')->pluck('id')
                );
            }
        }

        $mensajes = WhatsappMensaje::whereIn('id', $ultimos)->get();
        $telefonos = $mensajes->pluck('telefono')->all();

        $nombres = self::nombres($telefonos);
        $perfiles = self::perfiles($telefonos);
        $marcas = WhatsappVisto::whereIn('telefono', $telefonos)->get()->keyBy('telefono');
        $entrantes = self::ultimosEntrantes($telefonos);

        // Fijadas primero (la más reciente arriba); el resto, por el último mensaje
        $mensajes = $mensajes->sort(function (WhatsappMensaje $a, WhatsappMensaje $b) use ($marcas): int {
            $fa = $marcas->get($a->telefono)?->fijado_at;
            $fb = $marcas->get($b->telefono)?->fijado_at;

            return match (true) {
                ($fa !== null) !== ($fb !== null) => $fa !== null ? -1 : 1,
                $fa !== null && ! $fa->eq($fb) => $fb->lt($fa) ? -1 : 1,
                default => $b->id <=> $a->id,
            };
        })->values();

        return $mensajes->map(function (WhatsappMensaje $m) use ($nombres, $perfiles, $marcas, $entrantes): array {
            $ultimoEntrante = $entrantes[$m->telefono] ?? null;

            return [
                'telefono' => $m->telefono,
                'numero' => self::numero($m->telefono),
                'nombre' => $nombres[$m->telefono] ?? null,
                'perfil' => $perfiles[$m->telefono] ?? null,
                'texto' => Str::limit(self::texto($m), 70),
                'mio' => $m->direccion === 'saliente',
                'cuando' => $m->created_at,
                'sin_leer' => self::sinLeerDe($m->telefono, $marcas->get($m->telefono)?->visto_at)
                    ?: ($marcas->get($m->telefono)?->no_leido ? 1 : 0),
                'fijado' => $marcas->get($m->telefono)?->fijado_at !== null,
                'abierta' => $ultimoEntrante !== null && $ultimoEntrante->gt(now()->subHours(self::HORAS_DE_VENTANA)),
            ];
        })->values();
    }

    /**
     * Los mensajes con un celular, del más antiguo al más nuevo, listos para dibujar como en WhatsApp (28 de noviembre,
     * a pedido de Franz): las fotos, los audios y los documentos adentro, las reacciones pegadas a su mensaje, el
     * mensaje al que responde (la cita), las palomitas, el texto de verdad de las plantillas con su PDF y sus botones,
     * la ubicación y los contactos.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function hilo(string $telefono): Collection
    {
        $mensajes = WhatsappMensaje::with(['package:id,codigo', 'enviadoPor:id,name'])
            ->where('telefono', $telefono)
            ->latest('id')
            ->limit(self::MAXIMO_EN_HILO)
            ->get()
            ->reverse()
            ->values();

        $porWamid = $mensajes->filter(fn (WhatsappMensaje $m): bool => filled($m->wamid))->keyBy('wamid');

        // Las reacciones van pegadas al mensaje al que reaccionó: la última de cada uno (una vacía es que la quitó)
        $reacciones = [];

        foreach ($mensajes->where('tipo', 'reaction') as $r) {
            $destino = (string) ($r->payload['reaction']['message_id'] ?? '');

            if ($destino !== '' && $porWamid->has($destino)) {
                $reacciones[$destino] = (string) ($r->payload['reaction']['emoji'] ?? '');
            }
        }

        // Lo citado que quedó fuera de los últimos 200: una sola consulta
        $citados = $mensajes->map(fn (WhatsappMensaje $m): ?string => $m->payload['context']['id'] ?? null)
            ->filter()
            ->reject(fn (string $wamid): bool => $porWamid->has($wamid))
            ->unique()
            ->values();

        $deAntes = $citados->isEmpty()
            ? collect()
            : WhatsappMensaje::where('telefono', $telefono)->whereIn('wamid', $citados)->get()->keyBy('wamid');

        return $mensajes
            // Una reacción que encontró su mensaje ya está en él
            ->reject(fn (WhatsappMensaje $m): bool => $m->tipo === 'reaction'
                && $porWamid->has((string) ($m->payload['reaction']['message_id'] ?? '')))
            ->map(function (WhatsappMensaje $m) use ($porWamid, $deAntes, $reacciones): array {
                $cita = null;

                if (filled($idCitado = $m->payload['context']['id'] ?? $m->payload['context']['message_id'] ?? null)) {
                    $citado = $porWamid[$idCitado] ?? $deAntes[$idCitado] ?? null;
                    $cita = $citado ? [
                        'de' => $citado->direccion === 'saliente' ? 'Encarbox' : 'Cliente',
                        'texto' => Str::limit(self::texto($citado), 90),
                    ] : null;
                }

                return [
                    'id' => $m->id,
                    'wamid' => $m->wamid,
                    'mio' => $m->direccion === 'saliente',
                    'vista' => self::vista($m),
                    'texto' => self::textoDelGlobo($m),
                    'etiqueta' => self::etiqueta($m),
                    'paquete' => $m->package?->codigo,
                    'cuando' => $m->created_at,
                    'palomitas' => $m->direccion === 'saliente' ? self::palomitas($m) : null,
                    'fallo' => $m->estado === 'failed' ? MotivoWhatsapp::deNoLlegar(null, $m, 'El cliente') : null,
                    // Lo que sale solo lo firma el sistema; lo que alguien escribió en el panel lleva su nombre
                    'autor' => $m->direccion === 'saliente' ? ($m->enviadoPor?->name ?? 'Sistema') : null,
                    'archivo' => self::archivo($m),
                    'ubicacion' => self::ubicacion($m),
                    'contactos' => self::contactos($m),
                    'botones' => self::botones($m),
                    'boton_enlace' => self::botonEnlace($m),
                    'pdf' => self::pdf($m),
                    'imagen_plantilla' => self::imagenPlantilla($m),
                    'cita' => $cita,
                    'reaccion' => filled($reacciones[$m->wamid] ?? null) ? $reacciones[$m->wamid] : null,
                    'reenviado' => (bool) ($m->payload['context']['forwarded'] ?? false),
                ];
            })
            ->values();
    }

    /** Cómo se dibuja: un texto, una foto, un audio, una plantilla… */
    private static function vista(WhatsappMensaje $m): string
    {
        return match ($m->tipo) {
            'text' => 'texto',
            'image' => 'imagen',
            'sticker' => 'sticker',
            'audio' => 'audio',
            'video' => 'video',
            'document' => 'documento',
            'location' => 'ubicacion',
            'contacts' => 'contacto',
            'template' => 'plantilla',
            'reaction' => 'reaccion',
            'button' => 'boton',
            'interactive' => $m->direccion === 'entrante' ? 'boton' : 'botones',
            default => 'otro',
        };
    }

    /** El texto de adentro del globo: lo escrito, lo de debajo de una foto, el de la plantilla con sus datos. */
    private static function textoDelGlobo(WhatsappMensaje $m): ?string
    {
        return match ($m->tipo) {
            'text', 'interactive' => filled($m->contenido) ? (string) $m->contenido : null,
            'image', 'video', 'document' => filled($m->contenido) ? (string) $m->contenido : null,
            'button' => filled($m->contenido) ? (string) $m->contenido : null,
            'template' => PlantillasTexto::de($m)['texto'] ?? self::texto($m),
            'reaction' => filled($m->contenido) ? 'Reaccionó ' . $m->contenido . ' a un mensaje anterior' : 'Quitó su reacción a un mensaje',
            'location', 'contacts', 'audio', 'sticker' => null,
            default => 'Este tipo de mensaje no se puede ver aquí. Pídele al cliente que lo mande de otra forma.',
        };
    }

    /** ✓ enviado, ✓✓ entregado, ✓✓ en azul leído (como en WhatsApp). Si no llegó, va «No llegó» en rojo. */
    private static function palomitas(WhatsappMensaje $m): ?string
    {
        return match ($m->estado) {
            'sent' => 'enviado',
            'delivered' => 'entregado',
            'read' => 'leido',
            default => null,
        };
    }

    /** La foto, el audio, el video o el documento: dónde verlo y cómo está. */
    private static function archivo(WhatsappMensaje $m): ?array
    {
        if (! in_array($m->tipo, ArchivosWhatsapp::TIPOS, true)) {
            return null;
        }

        $meta = ArchivosWhatsapp::deMeta($m);
        $mime = $m->media_mime ?: ($meta['mime'] ?? null);
        $estado = ArchivosWhatsapp::estado($m);

        // Lo que manda el sistema sin copia (el QR de cobro): se dice qué era
        if ($estado === null) {
            $estado = 'sin_copia';
        }

        $listo = $estado === 'listo';
        $nombre = $m->media_nombre ?: ($meta['nombre'] ?? ($m->payload['document']['filename'] ?? null));

        return [
            'estado' => $estado,
            'url' => $listo ? route('filament.admin.whatsapp.archivo', ['mensaje' => $m->id]) : null,
            'bajar' => $listo ? route('filament.admin.whatsapp.archivo', ['mensaje' => $m->id, 'bajar' => 1]) : null,
            'nombre' => $nombre,
            'peso' => ArchivosWhatsapp::peso($m->media_bytes),
            'es' => match (true) {
                $m->tipo === 'sticker' || ($m->tipo === 'image' && str_starts_with((string) $mime, 'image/')) => 'imagen',
                $m->tipo === 'audio' => 'audio',
                $m->tipo === 'video' => 'video',
                $mime === 'application/pdf' => 'pdf',
                default => 'otro',
            },
            'se_muestra' => $listo && ArchivosWhatsapp::seMuestra($mime),
            'nota_voz' => $m->tipo === 'audio' && (bool) ($m->payload['audio']['voice'] ?? false),
            'del_sistema' => $m->direccion === 'saliente' && $m->enviado_por === null,
        ];
    }

    /** La ubicación que mandó el cliente: el lugar y el enlace para abrirla en Google Maps. */
    private static function ubicacion(WhatsappMensaje $m): ?array
    {
        $u = (array) ($m->payload['location'] ?? []);

        if ($m->tipo !== 'location' || ! isset($u['latitude'], $u['longitude'])) {
            return null;
        }

        $lat = (float) $u['latitude'];
        $lng = (float) $u['longitude'];

        return [
            'nombre' => filled($u['name'] ?? null) ? (string) $u['name'] : null,
            'direccion' => filled($u['address'] ?? null) ? (string) $u['address'] : null,
            'enlace' => 'https://www.google.com/maps/search/?api=1&query=' . $lat . ',' . $lng,
            'coordenadas' => number_format($lat, 5, '.', '') . ', ' . number_format($lng, 5, '.', ''),
            // La que usó el sistema para un domicilio queda con su paquete (la de la oficina, que manda el sistema, también:
            // esa no es para un domicilio)
            'para_domicilio' => $m->direccion === 'entrante' && $m->package_id !== null,
        ];
    }

    /** @return array<int, array{nombre: string, telefonos: array<int, string>}> los contactos que compartió */
    private static function contactos(WhatsappMensaje $m): array
    {
        if ($m->tipo !== 'contacts') {
            return [];
        }

        return collect((array) ($m->payload['contacts'] ?? []))
            ->map(fn ($c): array => [
                'nombre' => (string) ($c['name']['formatted_name'] ?? $c['name']['first_name'] ?? 'Contacto'),
                'telefonos' => collect((array) ($c['phones'] ?? []))->pluck('phone')->filter()->map(fn ($t): string => (string) $t)->values()->all(),
            ])
            ->values()
            ->all();
    }

    /** Los botones que llevaba lo que mandó Encarbox (una plantilla o un mensaje con botones). */
    private static function botones(WhatsappMensaje $m): array
    {
        if ($m->direccion !== 'saliente') {
            return [];
        }

        if ($m->tipo === 'template') {
            return PlantillasTexto::de($m)['botones'] ?? [];
        }

        $interactivo = (array) ($m->payload['interactive'] ?? []);

        return match ($interactivo['type'] ?? null) {
            'button' => collect((array) ($interactivo['action']['buttons'] ?? []))
                ->map(fn ($b): string => (string) ($b['reply']['title'] ?? ''))
                ->filter()
                ->values()
                ->all(),
            'location_request_message' => ['📍 Enviar ubicación'],
            default => [],
        };
    }

    /**
     * El botón que abre una página («Ver mi paquete», 4 de diciembre: App\Support\EnlacesWhatsapp), con su dirección, para
     * tocarlo también desde el panel. Null si el mensaje no lo lleva.
     *
     * @return array{texto: string, url: string}|null
     */
    private static function botonEnlace(WhatsappMensaje $m): ?array
    {
        $interactivo = (array) ($m->payload['interactive'] ?? []);
        $parametros = (array) ($interactivo['action']['parameters'] ?? []);

        if ($m->direccion !== 'saliente' || ($interactivo['type'] ?? null) !== 'cta_url' || ! filled($parametros['url'] ?? null)) {
            return null;
        }

        $url = (string) $parametros['url'];

        return preg_match('#^https?://#i', $url) === 1
            ? ['texto' => (string) ($parametros['display_text'] ?? 'Abrir'), 'url' => $url]
            : null;
    }

    /** El PDF de una plantilla (el ticket del aviso, el comprobante del recibo), para abrirlo desde la conversación. */
    private static function pdf(WhatsappMensaje $m): ?array
    {
        if ($m->tipo !== 'template') {
            return null;
        }

        $nombre = PlantillasTexto::de($m)['pdf'] ?? null;

        foreach ((array) ($m->payload['template']['components'] ?? []) as $c) {
            foreach ((array) ($c['parameters'] ?? []) as $parametro) {
                if (($parametro['type'] ?? '') === 'document') {
                    $nombre ??= (string) ($parametro['document']['filename'] ?? 'Documento.pdf');
                }
            }
        }

        if ($nombre === null) {
            return null;
        }

        // Lo arma el sistema de nuevo, con los datos de ahora: es el mismo PDF, salvo lo que se corrigió después
        $url = null;

        if ($m->package_id !== null && $m->package !== null) {
            $url = match (true) {
                in_array($m->plantilla, AvisoDestinatario::plantillas(), true) => route('ticket.show', $m->package_id),
                $m->plantilla === config('encarbox.whatsapp_plantillas.comprobante_remitente') => route('filament.admin.paquete.comprobante-remitente', $m->package_id),
                default => null,
            };
        }

        return ['nombre' => $nombre, 'url' => $url];
    }

    /**
     * La imagen que el cliente vio arriba de una plantilla (el ticket con el número y el QR, App\Services\TicketImagen):
     * en Conversaciones salía solo el texto. Se dibuja de nuevo con los datos de ahora, como el PDF. Null si la plantilla
     * no lleva imagen o no tiene paquete.
     */
    private static function imagenPlantilla(WhatsappMensaje $m): ?string
    {
        if ($m->tipo !== 'template' || $m->package_id === null) {
            return null;
        }

        $tieneImagen = collect((array) ($m->payload['template']['components'] ?? []))
            ->flatMap(fn ($c): array => (array) ($c['parameters'] ?? []))
            ->contains(fn ($p): bool => ($p['type'] ?? '') === 'image');

        return $tieneImagen && in_array($m->plantilla, AvisoDestinatario::plantillas(), true)
            ? route('ticket.imagen', $m->package_id)
            : null;
    }

    /** Los estados de un paquete en palabras cortas para el personal, con su color. */
    private const ESTADOS_PANEL = [
        'pendiente' => ['Esperando', 'warning'],
        'en_camino' => ['En traslado', 'info'],
        'entregado' => ['Entregado', 'success'],
        'devuelto' => ['Devuelto al remitente', 'gray'],
        'enviado' => ['Enviado a otro lugar', 'gray'],
        'abandonado' => ['Abandonado', 'danger'],
    ];

    /**
     * Los paquetes de ese celular, el más nuevo primero, para verlos al lado del chat (C, 23 de diciembre): el estado,
     * el casillero, lo que debe de almacenaje y los botones para entregarlo o ver el detalle. Al cliente nunca se le
     * manda esto: es solo para el personal.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function paquetesDelContacto(string $telefono): array
    {
        return Package::query()
            ->whereIn('destinatario_telefono', ['+' . $telefono, $telefono])
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(function (Package $p): array {
                [$estado, $color] = self::ESTADOS_PANEL[$p->estado] ?? [$p->estado, 'gray'];

                if ($p->estado === 'enviado' && filled($p->enviado_a)) {
                    $estado = 'Enviado a ' . $p->enviado_a;
                }

                // Lo mismo que calcula Entregar paquete: un domicilio pagado en marcha no debe almacenaje
                $aCobrar = $p->estado === 'pendiente'
                    ? (CobroDomicilio::pagado($p) && in_array($p->domicilio_estado, ['programado', 'en_ruta'], true)
                        ? 0.0
                        : max(0.0, round($p->almacenajeTotal() - (float) $p->almacenaje_pagado, 2)))
                    : null;

                return [
                    'codigo' => $p->codigo,
                    'descripcion' => $p->descripcion,
                    'estado' => $estado,
                    'color' => $color,
                    'casillero' => $p->estado === 'pendiente' ? $p->ubicacion : null,
                    'a_cobrar' => $aCobrar,
                    'bs' => $aCobrar !== null ? CobroDomicilio::bs($aCobrar) : null,
                    'domicilio' => $p->domicilio && in_array($p->domicilio_estado, ['programado', 'en_ruta'], true),
                    'fecha' => $p->created_at,
                    'entregar' => $p->estado === 'pendiente' ? \App\Filament\Pages\EntregaPaquete::getUrl(['paquete' => $p->id]) : null,
                    'detalle' => \App\Filament\Resources\PackageResource::getUrl('edit', ['record' => $p->id]),
                    'enviar_domicilio' => \App\Services\DomicilioAMano::sePuede($p) ? \App\Filament\Pages\EnviarADomicilio::getUrl(['paquete' => $p->id]) : null,
                ];
            })
            ->all();
    }

    /** A quién pertenece el celular, por los paquetes: "Juan Pérez" y, si se sabe, su papel. */
    public static function contacto(string $telefono): array
    {
        return [
            'telefono' => $telefono,
            'numero' => self::numero($telefono),
            'nombre' => self::nombres([$telefono])[$telefono] ?? null,
            // Como se llama en su WhatsApp («Mari 🌸»): lo manda Meta con cada mensaje suyo
            'perfil' => self::perfiles([$telefono])[$telefono] ?? null,
            'de_baja' => WhatsappBaja::estaDeBaja('+' . $telefono),
        ];
    }

    /**
     * Hasta cuándo se le puede responder: 24 horas desde su último mensaje. Null si ya pasó
     * (o si nunca escribió): ahí WhatsApp solo deja mandar plantillas.
     */
    public static function abiertaHasta(string $telefono): ?Carbon
    {
        $ultimo = WhatsappMensaje::where('telefono', $telefono)
            ->where('direccion', 'entrante')
            ->latest('id')
            ->value('created_at');

        if (! $ultimo) {
            return null;
        }

        $hasta = Carbon::parse($ultimo)->addHours(self::HORAS_DE_VENTANA);

        return $hasta->isFuture() ? $hasta : null;
    }

    /**
     * Responde con texto desde el panel. No lanza errores: si no se envió, "motivo" dice por qué.
     *
     * @return array{enviado: bool, motivo: ?string}
     */
    public static function responder(string $telefono, string $texto, ?int $usuarioId, ?string $citar = null): array
    {
        $texto = trim($texto);

        $motivo = match (true) {
            ! config('encarbox.whatsapp_api_enabled') => 'El envío por WhatsApp está apagado en el sistema.',
            $texto === '' => 'Escribe el mensaje.',
            mb_strlen($texto) > self::LARGO_MAXIMO => 'El mensaje es muy largo: máximo ' . self::LARGO_MAXIMO . ' letras.',
            self::abiertaHasta($telefono) === null => 'Ya pasaron 24 horas desde su último mensaje: WhatsApp no deja responderle hasta que vuelva a escribir.',
            default => null,
        };

        if ($motivo) {
            return ['enviado' => false, 'motivo' => $motivo];
        }

        // Solo se cita un mensaje de esta misma conversación
        $citar = filled($citar) && WhatsappMensaje::where('telefono', $telefono)->where('wamid', $citar)->exists()
            ? $citar
            : null;

        try {
            $respuesta = app(CloudApi::class)->enviarTexto($telefono, $texto, null, $citar);
        } catch (Throwable $e) {
            // El detalle técnico queda en el registro; en pantalla va un motivo que se entienda
            Log::warning('WhatsApp: no se pudo responder desde el panel: ' . Str::limit($e->getMessage(), 200));

            return [
                'enviado' => false,
                'motivo' => $e instanceof ConnectionException
                    ? 'No se pudo conectar con WhatsApp. Revisa el internet.'
                    : 'WhatsApp no aceptó el mensaje.',
            ];
        }

        // Queda anotado quién lo escribió
        if ($usuarioId && ($wamid = $respuesta['messages'][0]['id'] ?? null)) {
            WhatsappMensaje::where('wamid', $wamid)->update(['enviado_por' => $usuarioId]);
        }

        return ['enviado' => true, 'motivo' => null];
    }

    /**
     * Manda una foto o un documento desde el panel, con un texto debajo si se escribió. Como el texto, solo mientras el
     * cliente haya escrito en las últimas 24 horas. La foto se manda derecha, achicada y sin los datos de la cámara
     * (ArchivosWhatsapp::fotoParaEnviar), y queda una copia para verla en la conversación, como lo que llega. No lanza
     * errores: si no se envió, "motivo" dice por qué.
     *
     * @return array{enviado: bool, motivo: ?string}
     */
    /** Los emojis con los que el personal reacciona a un mensaje del cliente (B, 23 de diciembre). */
    public const EMOJIS_REACCION = ['👍', '❤️', '😂', '😮', '😢', '🙏'];

    /**
     * El personal reacciona a un mensaje del cliente, como en WhatsApp (B, 23 de diciembre). Solo a uno de esta
     * conversación que mandó el cliente, con uno de los emojis de la lista, y dentro de las 24 h.
     *
     * @return array{enviado: bool, motivo: ?string}
     */
    public static function reaccionar(string $telefono, string $wamid, string $emoji, ?int $usuarioId): array
    {
        $motivo = match (true) {
            ! config('encarbox.whatsapp_api_enabled') => 'El envío por WhatsApp está apagado en el sistema.',
            ! in_array($emoji, self::EMOJIS_REACCION, true) => 'Ese emoji no se puede usar.',
            self::abiertaHasta($telefono) === null => 'Ya pasaron 24 horas desde su último mensaje: WhatsApp no deja reaccionar hasta que vuelva a escribir.',
            ! WhatsappMensaje::where('telefono', $telefono)->where('wamid', $wamid)->where('direccion', 'entrante')->exists() => 'No se encontró ese mensaje del cliente.',
            default => null,
        };

        if ($motivo) {
            return ['enviado' => false, 'motivo' => $motivo];
        }

        try {
            $respuesta = app(CloudApi::class)->enviarReaccion($telefono, $wamid, $emoji);
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no se pudo reaccionar desde el panel: ' . Str::limit($e->getMessage(), 200));

            return [
                'enviado' => false,
                'motivo' => $e instanceof ConnectionException
                    ? 'No se pudo conectar con WhatsApp. Revisa el internet.'
                    : 'WhatsApp no aceptó la reacción.',
            ];
        }

        if ($usuarioId && ($nuevo = $respuesta['messages'][0]['id'] ?? null)) {
            WhatsappMensaje::where('wamid', $nuevo)->update(['enviado_por' => $usuarioId]);
        }

        return ['enviado' => true, 'motivo' => null];
    }

    public static function responderConArchivo(string $telefono, UploadedFile $archivo, string $texto, ?int $usuarioId): array
    {
        $texto = trim($texto);
        $mime = strtolower((string) $archivo->getMimeType());
        $esFoto = in_array($mime, ArchivosWhatsapp::FOTOS, true);

        $motivo = match (true) {
            ! config('encarbox.whatsapp_api_enabled') => 'El envío por WhatsApp está apagado en el sistema.',
            ! $esFoto && ! isset(ArchivosWhatsapp::DOCUMENTOS[$mime]) => 'Solo se pueden mandar fotos (JPG, PNG o WEBP) y documentos (PDF, Word, Excel o texto).',
            (int) $archivo->getSize() > ArchivosWhatsapp::MAX_BYTES_ENVIO => 'El archivo pesa más de 10 MB.',
            mb_strlen($texto) > 1024 => 'El texto debajo del archivo es muy largo: máximo 1024 letras.',
            self::abiertaHasta($telefono) === null => 'Ya pasaron 24 horas desde su último mensaje: WhatsApp no deja responderle hasta que vuelva a escribir.',
            default => null,
        };

        if ($motivo) {
            return ['enviado' => false, 'motivo' => $motivo];
        }

        $ruta = (string) $archivo->getRealPath();

        if ($esFoto) {
            $contenido = ArchivosWhatsapp::fotoParaEnviar($ruta);

            if ($contenido === null) {
                return ['enviado' => false, 'motivo' => 'No se pudo preparar la foto. Prueba con otra o mándala como documento.'];
            }

            $mime = 'image/jpeg';
            $nombre = 'foto-encarbox.jpg';
        } else {
            $contenido = (string) @file_get_contents($ruta);
            $nombre = self::nombreDelArchivo($archivo->getClientOriginalName(), ArchivosWhatsapp::DOCUMENTOS[$mime]);

            if ($contenido === '') {
                return ['enviado' => false, 'motivo' => 'No se pudo leer el archivo. Elígelo de nuevo.'];
            }
        }

        try {
            $api = app(CloudApi::class);
            $mediaId = $api->subirArchivo($contenido, $nombre, $mime);
            $respuesta = $esFoto
                ? $api->enviarImagen($telefono, $mediaId, $texto !== '' ? $texto : null)
                : $api->enviarDocumento($telefono, $mediaId, $nombre, $texto !== '' ? $texto : null);
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no se pudo mandar un archivo desde el panel: ' . Str::limit($e->getMessage(), 200));

            return [
                'enviado' => false,
                'motivo' => $e instanceof ConnectionException
                    ? 'No se pudo conectar con WhatsApp. Revisa el internet.'
                    : 'WhatsApp no aceptó el archivo.',
            ];
        }

        // Quién lo mandó, y una copia para verlo en la conversación (se borra a los 90 días, como lo que llega)
        if ($wamid = $respuesta['messages'][0]['id'] ?? null) {
            $mensaje = WhatsappMensaje::where('wamid', $wamid)->first();

            if ($mensaje !== null) {
                $mensaje->forceFill(['enviado_por' => $usuarioId])->save();

                try {
                    ArchivosWhatsapp::guardar($mensaje, $contenido, $mime, $esFoto ? null : $nombre);
                } catch (Throwable $e) {
                    Log::warning('WhatsApp: se mandó el archivo pero no se guardó su copia: ' . Str::limit($e->getMessage(), 160));
                }
            }
        }

        return ['enviado' => true, 'motivo' => null];
    }

    /** El nombre con el que le llega: el del archivo, sin lo que no va en un nombre, y con su terminación. */
    private static function nombreDelArchivo(string $original, string $extension): string
    {
        $base = trim((string) preg_replace('/[^\pL\pN ._()-]+/u', ' ', pathinfo($original, PATHINFO_FILENAME)));
        $base = Str::limit($base !== '' ? $base : 'Documento Encarbox', 80, '');

        return $base . '.' . $extension;
    }

    /**
     * Alguien abrió la conversación: lo que había deja de figurar como nuevo, para todo el personal. Y en el celular del
     * cliente sus mensajes se ponen con las palomitas azules (lo eligió Franz el 28 de noviembre, como WhatsApp).
     */
    public static function marcarVista(string $telefono): void
    {
        WhatsappVisto::updateOrCreate(['telefono' => $telefono], ['visto_at' => now(), 'no_leido' => false]);

        self::marcarLeidoEnWhatsapp($telefono);
    }

    /**
     * El último mensaje del cliente, marcado como leído en WhatsApp (marca también los de antes). Una sola vez por
     * mensaje: la página se actualiza cada 10 segundos y no hace falta decírselo a Meta cada vez. Con el envío apagado o
     * en la demo, nada.
     */
    private static function marcarLeidoEnWhatsapp(string $telefono): void
    {
        if (! config('encarbox.whatsapp_api_enabled') || Demo::activo()) {
            return;
        }

        try {
            $ultimo = WhatsappMensaje::where('telefono', $telefono)
                ->where('direccion', 'entrante')
                ->whereNotNull('wamid')
                ->where('created_at', '>=', now()->subDays(30))
                ->latest('id')
                ->first(['id', 'wamid']);

            if ($ultimo === null || ! Cache::add('whatsapp.leido.' . $ultimo->id, true, now()->addDays(31))) {
                return;
            }

            MarcarLeidoWhatsapp::dispatch((string) $ultimo->wamid)->afterResponse();
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no se pudo pedir que se marque como leído: ' . Str::limit($e->getMessage(), 160));
        }
    }

    /**
     * Cuántas conversaciones tienen algo escrito por el cliente que nadie leyó (el número del menú).
     * Cuentan los textos, fotos y audios. Los botones y las ubicaciones para un domicilio no: esos los atiende el
     * sistema solo (paraLeer).
     */
    /** Marca una conversación como «no leída» a mano (D, 23 de diciembre): vuelve a figurar como nueva. */
    public static function marcarNoLeido(string $telefono): void
    {
        // Si nunca se vio, ya figura como nueva: no hace falta nada
        WhatsappVisto::where('telefono', $telefono)->update(['no_leido' => true]);
    }

    /** Fija o quita de fijadas una conversación (D): las fijadas van arriba de la lista. */
    public static function fijar(string $telefono, bool $fijar): void
    {
        self::guardarMarca($telefono, ['fijado_at' => $fijar ? now() : null]);
    }

    /** Guarda la nota interna de una conversación (D), que el cliente no ve. Vacía la borra. */
    public static function guardarNota(string $telefono, ?string $nota): void
    {
        $nota = trim((string) $nota);
        self::guardarMarca($telefono, ['nota' => $nota !== '' ? Str::limit($nota, 1000, '') : null]);
    }

    /** El estado de una conversación para el panel: si está fijada, si se marcó no leída y su nota. */
    public static function estadoConversacion(string $telefono): array
    {
        $m = WhatsappVisto::where('telefono', $telefono)->first();

        return [
            'fijado' => $m?->fijado_at !== null,
            'no_leido' => (bool) ($m?->no_leido),
            'nota' => $m?->nota,
        ];
    }

    /** Guarda algo en la marca de una conversación sin tocar «visto»; si nunca se vio, la deja figurando como nueva. */
    private static function guardarMarca(string $telefono, array $datos): void
    {
        $marca = WhatsappVisto::firstOrNew(['telefono' => $telefono]);

        if ($marca->visto_at === null) {
            $marca->visto_at = Carbon::createFromTimestamp(0);
        }

        $marca->fill($datos)->save();
    }

    public static function conNovedades(): int
    {
        return self::conSinLeer()->distinct()->count('whatsapp_mensajes.telefono');
    }

    /** Cuántas hay en cada filtro de arriba de la lista (sin contar la búsqueda). @return array<string, int> */
    public static function cuentas(): array
    {
        return [
            'todos' => WhatsappMensaje::where('telefono', '!=', '')->distinct()->count('telefono'),
            'sin_leer' => self::conNovedades(),
            'escribieron' => self::queEscribieron()->distinct()->count('telefono'),
        ];
    }

    /** Los celulares con algo escrito por el cliente que nadie leyó (la misma regla que el número del menú). */
    private static function conSinLeer(): Builder
    {
        return self::paraLeer(WhatsappMensaje::query())
            ->leftJoin('whatsapp_vistos', 'whatsapp_vistos.telefono', '=', 'whatsapp_mensajes.telefono')
            ->where(fn ($q) => $q->whereNull('whatsapp_vistos.visto_at')
                ->orWhereColumn('whatsapp_mensajes.created_at', '>', 'whatsapp_vistos.visto_at')
                ->orWhere('whatsapp_vistos.no_leido', true))
            ->select('whatsapp_mensajes.telefono');
    }

    /** Los celulares que alguna vez mandaron algo (un texto, una foto, un botón): no solo recibieron avisos. */
    private static function queEscribieron(): Builder
    {
        return WhatsappMensaje::query()
            ->where('direccion', 'entrante')
            ->where('telefono', '!=', '')
            ->select('telefono');
    }

    /**
     * ¿Ese cliente escribió algo que nadie leyó todavía? Abrir la conversación lo da por leído, para todos: con eso se
     * apaga su aviso en la campana del panel (App\Services\Avisos\AvisosPanel).
     */
    public static function tieneSinLeer(string $telefono): bool
    {
        return self::cuantosSinLeer($telefono) > 0;
    }

    /** Cuántos mensajes de esa conversación faltan leer: la cuenta del aviso al celular (AvisosCelular::deMensaje). */
    public static function cuantosSinLeer(string $telefono): int
    {
        return self::sinLeerDe($telefono, WhatsappVisto::where('telefono', $telefono)->value('visto_at'));
    }

    /** Lo que el cliente manda al tocar algo que el sistema ya responde solo. */
    private const TIPOS_AUTOMATICOS = ['button', 'interactive'];

    /**
     * Lo que el cliente mandó en los últimos 7 días y alguien tiene que leer: todo, menos los botones y la ubicación
     * que el sistema usó para un domicilio (queda con su paquete). Una ubicación que llegó sin que se la pidiera, sí:
     * nadie la atendió (también va a la campana del panel).
     */
    private static function paraLeer(Builder $consulta): Builder
    {
        return $consulta
            ->where('whatsapp_mensajes.direccion', 'entrante')
            ->whereNotIn('whatsapp_mensajes.tipo', self::TIPOS_AUTOMATICOS)
            ->where(fn ($q) => $q->where('whatsapp_mensajes.tipo', '!=', 'location')->orWhereNull('whatsapp_mensajes.package_id'))
            ->where('whatsapp_mensajes.created_at', '>=', now()->subDays(7));
    }

    private static function sinLeerDe(string $telefono, mixed $visto): int
    {
        return self::paraLeer(WhatsappMensaje::query()->where('telefono', $telefono))
            ->when($visto, fn ($q) => $q->where('created_at', '>', $visto))
            ->count();
    }

    /** @return array<string, Carbon> el último mensaje que escribió cada celular */
    private static function ultimosEntrantes(array $telefonos): array
    {
        return WhatsappMensaje::whereIn('telefono', $telefonos)
            ->where('direccion', 'entrante')
            ->selectRaw('telefono, MAX(created_at) as ultimo')
            ->groupBy('telefono')
            ->pluck('ultimo', 'telefono')
            ->map(fn ($momento) => Carbon::parse($momento))
            ->all();
    }

    /**
     * Lo que se lee de un mensaje en una línea: en la lista de conversaciones y en una cita. Una plantilla, con su texto
     * de verdad si Meta lo dio (PlantillasTexto); si no, se dice cuál fue.
     */
    private static function texto(WhatsappMensaje $m): string
    {
        $escrito = filled($m->contenido) ? (string) $m->contenido : null;

        if ($m->tipo === 'template') {
            if (filled($real = PlantillasTexto::de($m)['texto'] ?? null)) {
                return preg_replace('/\s+/u', ' ', $real);
            }

            $plantillas = config('encarbox.whatsapp_plantillas');

            return match (true) {
                in_array($m->plantilla, AvisoDestinatario::plantillas(), true) => 'Aviso: tiene un paquete en Encarbox, con su ticket y los botones para elegir cómo recibirlo.',
                $m->plantilla === $plantillas['comprobante_remitente'] => 'Comprobante del recibo, con el PDF de sus paquetes.',
                default => 'Plantilla ' . $m->plantilla,
            };
        }

        $documento = $m->media_nombre ?: ($m->payload['document']['filename'] ?? null);

        return match ($m->tipo) {
            'image' => '📷 ' . ($escrito ?? 'Foto'),
            'sticker' => 'Sticker',
            'audio' => '🎤 ' . (($m->payload['audio']['voice'] ?? false) ? 'Nota de voz' : 'Audio'),
            'video' => '🎥 ' . ($escrito ?? 'Video'),
            'document' => '📄 ' . ($escrito ?? $documento ?? 'Documento'),
            'location' => '📍 Ubicación',
            'contacts' => '👤 ' . ($m->payload['contacts'][0]['name']['formatted_name'] ?? 'Contacto'),
            'reaction' => $escrito !== null ? 'Reaccionó ' . $escrito : 'Quitó su reacción',
            'button' => 'Tocó «' . ($escrito ?? 'un botón') . '»',
            'interactive' => $m->direccion === 'entrante' ? 'Tocó «' . ($escrito ?? 'un botón') . '»' : ($escrito ?? 'Mensaje con botones'),
            'text' => $escrito ?? '',
            default => 'Mensaje que no se puede ver aquí',
        };
    }

    /** Una palabra arriba del globo cuando no es un texto común. */
    private static function etiqueta(WhatsappMensaje $m): ?string
    {
        // Lo que tocó en un botón ya lo dice el globo: «Tocó «Quiero domicilio»»
        return $m->tipo === 'template' ? 'Plantilla' : null;
    }

    /** "59170000000" → "70000000", como lo dice el personal. */
    private static function numero(string $telefono): string
    {
        return Telefono::corto('+' . $telefono);
    }

    /**
     * El nombre de cada celular según los paquetes: como destinatario o, si no, como remitente.
     * Los paquetes guardan "+59170000000" y los mensajes "59170000000".
     *
     * @return array<string, string>
     */
    private static function nombres(array $telefonos): array
    {
        if ($telefonos === []) {
            return [];
        }

        $conMas = array_map(fn (string $t): string => '+' . $t, $telefonos);
        $nombres = [];

        foreach ([['remitente_telefono', 'remitente_nombre'], ['destinatario_telefono', 'destinatario_nombre']] as [$campo, $nombre]) {
            // Los más nuevos al final: se queda el nombre más reciente, y el de destinatario pisa al de remitente
            Package::whereIn($campo, $conMas)->orderBy('id')->get([$campo, $nombre])
                ->each(function (Package $p) use (&$nombres, $campo, $nombre): void {
                    if (filled($p->{$nombre})) {
                        $nombres[ltrim((string) $p->{$campo}, '+')] = (string) $p->{$nombre};
                    }
                });
        }

        return $nombres;
    }

    /**
     * Cómo se llama cada celular en su WhatsApp, por el último mensaje suyo que lo trajo.
     *
     * @return array<string, string>
     */
    private static function perfiles(array $telefonos): array
    {
        if ($telefonos === []) {
            return [];
        }

        $ultimos = WhatsappMensaje::query()
            ->selectRaw('MAX(id) as id')
            ->whereIn('telefono', $telefonos)
            ->whereNotNull('perfil')
            ->groupBy('telefono')
            ->pluck('id');

        return WhatsappMensaje::whereIn('id', $ultimos)->pluck('perfil', 'telefono')->map(fn ($p): string => (string) $p)->all();
    }

    /** Los celulares (como en los mensajes) de las personas cuyo nombre contiene el texto buscado. */
    private static function telefonosDe(string $nombre): array
    {
        // También por el nombre de su WhatsApp
        $porPerfil = WhatsappMensaje::query()
            ->where('perfil', 'like', "%{$nombre}%")
            ->distinct()
            ->limit(200)
            ->pluck('telefono')
            ->all();

        $porPaquete = Package::query()
            ->where('destinatario_nombre', 'like', "%{$nombre}%")
            ->orWhere('remitente_nombre', 'like', "%{$nombre}%")
            ->limit(200)
            ->get(['destinatario_nombre', 'destinatario_telefono', 'remitente_nombre', 'remitente_telefono'])
            ->flatMap(fn (Package $p): array => array_filter([
                stripos((string) $p->destinatario_nombre, $nombre) !== false ? $p->destinatario_telefono : null,
                stripos((string) $p->remitente_nombre, $nombre) !== false ? $p->remitente_telefono : null,
            ]))
            ->map(fn ($t): string => ltrim((string) $t, '+'))
            ->all();

        return array_values(array_unique(array_merge($porPerfil, $porPaquete)));
    }
}
