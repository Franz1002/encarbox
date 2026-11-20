<?php

namespace App\Services\WhatsApp;

use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Models\WhatsappVisto;
use App\Services\AvisoDestinatario;
use App\Support\MotivoWhatsapp;
use App\Support\Telefono;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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

    /** Cuántas conversaciones se listan y cuántos mensajes se muestran de cada una. */
    public const MAXIMO_EN_LISTA = 80;

    public const MAXIMO_EN_HILO = 200;

    /** Lo más largo que se puede escribir en una respuesta. */
    public const LARGO_MAXIMO = 1000;

    /**
     * Las conversaciones, la más reciente primero. $buscar: parte del nombre o del celular.
     *
     * @return Collection<int, array{telefono: string, numero: string, nombre: ?string, texto: string, mio: bool, cuando: Carbon, sin_leer: int, abierta: bool}>
     */
    public static function lista(string $buscar = ''): Collection
    {
        $buscar = trim($buscar);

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
            ->groupBy('telefono')
            ->orderByDesc('id')
            ->limit(self::MAXIMO_EN_LISTA)
            ->pluck('id');

        $mensajes = WhatsappMensaje::whereIn('id', $ultimos)->orderByDesc('id')->get();
        $telefonos = $mensajes->pluck('telefono')->all();

        $nombres = self::nombres($telefonos);
        $vistos = WhatsappVisto::whereIn('telefono', $telefonos)->pluck('visto_at', 'telefono');
        $entrantes = self::ultimosEntrantes($telefonos);

        return $mensajes->map(function (WhatsappMensaje $m) use ($nombres, $vistos, $entrantes): array {
            $ultimoEntrante = $entrantes[$m->telefono] ?? null;

            return [
                'telefono' => $m->telefono,
                'numero' => self::numero($m->telefono),
                'nombre' => $nombres[$m->telefono] ?? null,
                'texto' => Str::limit(self::texto($m), 70),
                'mio' => $m->direccion === 'saliente',
                'cuando' => $m->created_at,
                'sin_leer' => self::sinLeerDe($m->telefono, $vistos[$m->telefono] ?? null),
                'abierta' => $ultimoEntrante !== null && $ultimoEntrante->gt(now()->subHours(self::HORAS_DE_VENTANA)),
            ];
        })->values();
    }

    /**
     * Los mensajes con un celular, del más antiguo al más nuevo, listos para dibujar.
     *
     * @return Collection<int, array{id: int, mio: bool, texto: string, etiqueta: ?string, paquete: ?string, cuando: Carbon, estado: ?string, fallo: ?string, autor: ?string}>
     */
    public static function hilo(string $telefono): Collection
    {
        return WhatsappMensaje::with(['package:id,codigo', 'enviadoPor:id,name'])
            ->where('telefono', $telefono)
            ->latest('id')
            ->limit(self::MAXIMO_EN_HILO)
            ->get()
            ->reverse()
            ->values()
            ->map(fn (WhatsappMensaje $m): array => [
                'id' => $m->id,
                'mio' => $m->direccion === 'saliente',
                'texto' => self::texto($m),
                'etiqueta' => self::etiqueta($m),
                'paquete' => $m->package?->codigo,
                'cuando' => $m->created_at,
                'estado' => $m->direccion === 'saliente' ? (WhatsappMensaje::ESTADOS[$m->estado] ?? null) : null,
                'fallo' => $m->estado === 'failed'
                    ? MotivoWhatsapp::deNoLlegar(null, $m, 'El cliente')
                    : null,
                // Lo que sale solo lo firma el sistema; lo que alguien escribió en el panel lleva su nombre
                'autor' => $m->direccion === 'saliente' ? ($m->enviadoPor?->name ?? 'Sistema') : null,
            ]);
    }

    /** A quién pertenece el celular, por los paquetes: "Juan Pérez" y, si se sabe, su papel. */
    public static function contacto(string $telefono): array
    {
        return [
            'telefono' => $telefono,
            'numero' => self::numero($telefono),
            'nombre' => self::nombres([$telefono])[$telefono] ?? null,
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
    public static function responder(string $telefono, string $texto, ?int $usuarioId): array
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

        try {
            $respuesta = app(CloudApi::class)->enviarTexto($telefono, $texto);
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

    /** Alguien abrió la conversación: lo que había deja de figurar como nuevo, para todo el personal. */
    public static function marcarVista(string $telefono): void
    {
        WhatsappVisto::updateOrCreate(['telefono' => $telefono], ['visto_at' => now()]);
    }

    /**
     * Cuántas conversaciones tienen algo escrito por el cliente que nadie leyó (el número del menú).
     * Cuentan los textos, fotos y audios. Los botones y las ubicaciones para un domicilio no: esos los atiende el
     * sistema solo (paraLeer).
     */
    public static function conNovedades(): int
    {
        return self::paraLeer(WhatsappMensaje::query())
            ->leftJoin('whatsapp_vistos', 'whatsapp_vistos.telefono', '=', 'whatsapp_mensajes.telefono')
            ->where(fn ($q) => $q->whereNull('whatsapp_vistos.visto_at')
                ->orWhereColumn('whatsapp_mensajes.created_at', '>', 'whatsapp_vistos.visto_at'))
            ->distinct()
            ->count('whatsapp_mensajes.telefono');
    }

    /**
     * ¿Ese cliente escribió algo que nadie leyó todavía? Abrir la conversación lo da por leído, para todos: con eso se
     * apaga su aviso en la campana del panel (App\Services\Avisos\AvisosPanel).
     */
    public static function tieneSinLeer(string $telefono): bool
    {
        return self::sinLeerDe($telefono, WhatsappVisto::where('telefono', $telefono)->value('visto_at')) > 0;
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

    /** Lo que se lee de un mensaje. Una plantilla no guarda su texto: se dice cuál fue. */
    private static function texto(WhatsappMensaje $m): string
    {
        if (filled($m->contenido)) {
            return $m->tipo === 'location' ? 'Ubicación enviada' : (string) $m->contenido;
        }

        if ($m->tipo === 'template') {
            $plantillas = config('encarbox.whatsapp_plantillas');

            return match (true) {
                in_array($m->plantilla, AvisoDestinatario::plantillas(), true) => 'Aviso: tiene un paquete en Encarbox, con su ticket y los botones para elegir cómo recibirlo.',
                $m->plantilla === $plantillas['comprobante_remitente'] => 'Comprobante del recibo, con el PDF de sus paquetes.',
                default => 'Plantilla ' . $m->plantilla,
            };
        }

        return match ($m->tipo) {
            'image' => 'Foto',
            'document' => 'Documento',
            'audio' => 'Audio',
            'video' => 'Video',
            'sticker' => 'Sticker',
            'location' => 'Ubicación enviada',
            'reaction' => 'Reacción',
            'contacts' => 'Contacto',
            'interactive' => 'Mensaje con botones',
            default => 'Mensaje (' . $m->tipo . ')',
        };
    }

    /** Una palabra arriba del globo cuando no es un texto común. */
    private static function etiqueta(WhatsappMensaje $m): ?string
    {
        return match (true) {
            $m->tipo === 'template' => 'Plantilla',
            $m->tipo === 'button', $m->direccion === 'entrante' && $m->tipo === 'interactive' => 'Tocó un botón',
            $m->tipo === 'location' => 'Ubicación',
            in_array($m->tipo, ['image', 'document', 'audio', 'video'], true) && $m->direccion === 'entrante' => 'Archivo',
            default => null,
        };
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

    /** Los celulares (como en los mensajes) de las personas cuyo nombre contiene el texto buscado. */
    private static function telefonosDe(string $nombre): array
    {
        return Package::query()
            ->where('destinatario_nombre', 'like', "%{$nombre}%")
            ->orWhere('remitente_nombre', 'like', "%{$nombre}%")
            ->limit(200)
            ->get(['destinatario_nombre', 'destinatario_telefono', 'remitente_nombre', 'remitente_telefono'])
            ->flatMap(fn (Package $p): array => array_filter([
                stripos((string) $p->destinatario_nombre, $nombre) !== false ? $p->destinatario_telefono : null,
                stripos((string) $p->remitente_nombre, $nombre) !== false ? $p->remitente_telefono : null,
            ]))
            ->map(fn ($t): string => ltrim((string) $t, '+'))
            ->unique()
            ->values()
            ->all();
    }
}
