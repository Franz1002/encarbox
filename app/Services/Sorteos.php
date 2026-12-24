<?php

namespace App\Services;

use App\Jobs\ConfirmarInscripcionSorteo;
use App\Models\Package;
use App\Models\Sorteo;
use App\Models\SorteoParticipante;
use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\CloudApi;
use App\Support\NombreYApellido;
use App\Support\Telefono;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * El sorteo con ruleta para el live de TikTok (24 de diciembre, a pedido de Franz). El cliente escribe «encarbox» al
 * WhatsApp del sistema y entra solo, con el nombre de sus paquetes.
 *
 * Participan los clientes (quien dejó o recibió un paquete con ese celular) o, con la casilla «para todos», cualquiera que
 * escriba. A quien no puede participar se le dice, y no aparece: todos los que se ven en la ruleta pueden ganar y con la
 * misma probabilidad, sean clientes o no. El ganador lo elige el servidor (random_int) y la ruleta solo lo muestra.
 */
final class Sorteos
{
    public const VASO = 'vaso';

    public const CANASTON = 'canaston';

    /** Como queda en la lista: «Canastón» o, si ya tenía su vaso, «Vaso 3 + Canastón». */
    public const CANASTON_TEXTO = 'Canastón';

    /** Con esto al lado de «encarbox» pregunta por otra cosa: sigue el camino de siempre. */
    private const PREGUNTAN = ['donde', 'cuando', 'cuanto', 'cuantos', 'como', 'quien', 'paquete', 'paquetes', 'pedido', 'encomienda', 'encargo',
        'envio', 'enviar', 'recoger', 'recojo', 'domicilio', 'ubicacion', 'direccion', 'horario', 'hora', 'atienden', 'abierto', 'precio', 'costo',
        'cuesta', 'pagar', 'pago', 'qr', 'llego', 'llega', 'no', 'reclamo', 'consulta', 'informacion', 'ayuda'];

    /** Un saludo a Encarbox no es pedir participar (es 24 de diciembre), salvo que además hable del sorteo. */
    private const SALUDAN = ['gracias', 'feliz', 'felices', 'felicidades', 'bendiciones', 'saludos', 'navidad', 'fiestas'];

    /** Se parecen a «encarbox» y son otra palabra. */
    private const OTRA_PALABRA = ['encargo', 'encargos', 'encarga', 'encargue', 'encarar', 'encara'];

    /** Con esto empieza la respuesta a quien no podía participar: por ella se sabe a quién decirle «ahora sí». */
    private const SOLO_CLIENTES = 'Este sorteo es para clientes';

    /** Con más palabras que estas al lado ya es un mensaje, no la palabra con un nombre. */
    private const MAXIMO_AL_LADO = 8;

    public static function actual(): ?Sorteo
    {
        return Sorteo::query()->latest('id')->first();
    }

    /**
     * ¿Es el mensaje para participar? «encarbox» como lo escriban: con otras mayúsculas, con una o dos letras mal
     * («encarobox», «encarvox»), partida («en carbox») o con su nombre («Encarbox Ana Rojas»). «Encarbox, ¿dónde está mi
     * paquete?» y «Feliz Navidad, Encarbox» no: su nombre se ve en vivo, así que entra solo quien lo pidió.
     */
    public static function pideParticipar(?string $texto): bool
    {
        $palabras = preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii((string) $texto)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $resto = self::sinLaPalabra($palabras);

        if ($resto === null) {
            return false;
        }

        if ($resto === []) {
            return true;
        }

        if (count($resto) > self::MAXIMO_AL_LADO || str_contains((string) $texto, '?') || array_intersect($resto, self::PREGUNTAN) !== []) {
            return false;
        }

        $hablaDelSorteo = array_filter($resto, fn (string $p): bool => str_starts_with($p, 'partici') || str_starts_with($p, 'sorte')) !== [];

        return $hablaDelSorteo || array_intersect($resto, self::SALUDAN) === [];
    }

    /** Lo que queda al quitar «encarbox» (o algo muy parecido, entera o partida en dos), o null si no está. */
    private static function sinLaPalabra(array $palabras): ?array
    {
        foreach ([1, 2] as $juntas) {
            for ($i = 0; $i + $juntas <= count($palabras); $i++) {
                $palabra = implode('', array_slice($palabras, $i, $juntas));

                // Partida en dos se acepta con un solo error: juntar dos palabras cualquiera se parece más fácil
                if (strlen($palabra) <= 20 && levenshtein($palabra, 'encarbox') <= 3 - $juntas && ! in_array($palabra, self::OTRA_PALABRA, true)) {
                    array_splice($palabras, $i, $juntas);

                    return $palabras;
                }
            }
        }

        return null;
    }

    /** El nombre del cliente según sus paquetes (de cualquier sucursal), o null si con ese celular no hay ninguno. */
    public static function nombreDeCliente(string $telefono): ?string
    {
        foreach (['destinatario', 'remitente'] as $quien) {
            $nombre = Package::withoutGlobalScope(Package::FILTRO_SUCURSAL)
                ->where($quien . '_telefono', $telefono)
                ->whereNotNull($quien . '_nombre')
                ->where($quien . '_nombre', '!=', '')
                ->latest('id')
                ->value($quien . '_nombre');

            if (filled($nombre)) {
                return Str::limit(NombreYApellido::de($nombre), 110, '');
            }
        }

        return null;
    }

    /**
     * Lo suma si es cliente o si el sorteo es para todos. Devuelve «nuevo», «ya_estaba» o «no_es_cliente». Quien no es
     * cliente entra con el nombre de su WhatsApp ($perfil).
     */
    public static function sumar(Sorteo $sorteo, string $telefono, ?string $perfil = null): string
    {
        $nombre = self::nombreDeCliente($telefono);

        if ($nombre === null && ! $sorteo->para_todos) {
            return 'no_es_cliente';
        }

        $participante = $sorteo->participantes()->firstOrCreate(['telefono' => $telefono], [
            'nombre' => $nombre ?? self::nombreDePerfil($perfil, $telefono),
            'es_cliente' => $nombre !== null,
        ]);

        return $participante->wasRecentlyCreated ? 'nuevo' : 'ya_estaba';
    }

    /** El nombre de su WhatsApp, sin emojis ni signos (se lee en la ruleta); si no queda nada, «Participante 4321». */
    private static function nombreDePerfil(?string $perfil, string $telefono): string
    {
        $limpio = (string) preg_replace("/[^\p{L}\p{M}\p{N} .'-]+/u", ' ', (string) $perfil);
        $limpio = trim((string) preg_replace('/\s+/u', ' ', $limpio));

        return preg_match('/\p{L}{2}/u', $limpio) === 1 ? Str::limit($limpio, 30, '') : 'Participante ' . substr($telefono, -4);
    }

    /** Lo que llega por WhatsApp (ProcesadorWebhook). Con las inscripciones cerradas, el mensaje sigue su camino de siempre. */
    public static function recibir(WhatsappMensaje $mensaje, CloudApi $api): bool
    {
        if (! self::pideParticipar($mensaje->contenido)) {
            return false;
        }

        $sorteo = self::actual();
        $telefono = self::telefonoDe($mensaje);

        if (! $sorteo?->abierto || $telefono === null) {
            return false;
        }

        $resultado = self::sumar($sorteo, $telefono, $mensaje->perfil);
        self::responder($sorteo, $telefono, $mensaje->telefono, $resultado, $api);

        return true;
    }

    /** Le contesta a quien escribió la palabra (o, desde la cola, a quien se sumó después). */
    public static function responder(Sorteo $sorteo, string $telefono, string $para, string $resultado, CloudApi $api): void
    {
        // La misma respuesta, una vez cada 10 minutos por número: hay quien escribe la palabra muchas veces
        if (Cache::add("sorteo:{$sorteo->id}:{$resultado}:{$telefono}", true, now()->addMinutes(10))) {
            try {
                $api->enviarTexto($para, self::respuesta($sorteo, $telefono, $resultado));
            } catch (Throwable $e) {
                Log::warning('WhatsApp: la respuesta del sorteo no salió: ' . $e->getMessage());
            }
        }
    }

    /** ¿Hoy se le contestó que el sorteo era solo para clientes? */
    public static function leDijimosQueNo(string $telefono): bool
    {
        return WhatsappMensaje::query()
            ->where('direccion', 'saliente')->where('telefono', ltrim($telefono, '+'))
            ->where('created_at', '>=', now()->startOfDay())
            ->where('contenido', 'like', '%' . self::SOLO_CLIENTES . '%')
            ->exists();
    }

    private static function respuesta(Sorteo $sorteo, string $telefono, string $resultado): string
    {
        if ($resultado === 'no_es_cliente') {
            return '¡Gracias por escribirnos! 🎄 ' . self::SOLO_CLIENTES . ' que ya enviaron o recibieron un paquete con Encarbox, '
                . 'y con este celular todavía no tenemos ninguno. Cuando use nuestro servicio, podrá participar en los próximos. ¡Feliz Navidad!';
        }

        $nombre = $sorteo->participantes()->where('telefono', $telefono)->value('nombre');

        return match ($resultado) {
            'ahora_si' => "¡Buenas noticias, {$nombre}! 🎁 Abrimos el sorteo de Encarbox para todos: ahora sí, usted ya está participando.",
            'nuevo' => "¡Listo, {$nombre}! 🎁 Ya participa en el sorteo de Encarbox.",
            default => "{$nombre}, usted ya está participando. 🎁",
        }
            . ' Lo esperamos en vivo en nuestro TikTok: https://www.tiktok.com/@encarbox.cbba'
            . "\n\n" . ($sorteo->numero_completo ? 'Su nombre y su celular' : 'Su nombre y los últimos 4 números de su celular')
            . ' se verán en la ruleta del live. Si no desea participar, avísenos por aquí. ¡Suerte!';
    }

    /**
     * Los que escribieron la palabra hoy y todavía no están: antes de abrir las inscripciones, o antes de abrirlo a todos.
     * A cada uno se le confirma (en la cola), también que su nombre se verá. Devuelve cuántos entraron.
     */
    public static function sumarLosDeHoy(Sorteo $sorteo): int
    {
        $entraron = 0;

        WhatsappMensaje::query()
            ->where('direccion', 'entrante')->where('tipo', 'text')
            ->where('created_at', '>=', now()->startOfDay())
            ->orderByDesc('id')
            ->get(['id', 'telefono', 'contenido', 'perfil'])
            ->filter(fn (WhatsappMensaje $m): bool => self::pideParticipar($m->contenido))
            ->unique('telefono')
            ->each(function (WhatsappMensaje $m) use ($sorteo, &$entraron): void {
                $telefono = self::telefonoDe($m);

                if ($telefono === null || self::sumar($sorteo, $telefono, $m->perfil) !== 'nuevo') {
                    return;
                }

                $entraron++;
                ConfirmarInscripcionSorteo::dispatch((int) $sorteo->participantes()->where('telefono', $telefono)->value('id'));
            });

        return $entraron;
    }

    /**
     * Elige un ganador, todos con la misma probabilidad: por un vaso, entre los que todavía no ganaron; por el canastón,
     * entre todos, también los que ya tienen su vaso. Con el sorteo bloqueado mientras
     * dura: dos toques seguidos no sacan dos veces al mismo. Null si no queda nadie o si el canastón ya salió.
     *
     * @return array{ganador: SorteoParticipante, premio: string, participantes: \Illuminate\Support\Collection}|null
     */
    public static function sortear(Sorteo $sorteo, string $premio): ?array
    {
        return DB::transaction(function () use ($sorteo, $premio): ?array {
            Sorteo::whereKey($sorteo->id)->lockForUpdate()->first();

            $entregados = $sorteo->participantes()->whereNotNull('gano_at')->whereNull('anulado_at');

            if ($premio === self::CANASTON) {
                if ((clone $entregados)->where('premio', 'like', '%' . self::CANASTON_TEXTO)->exists()) {
                    return null;
                }

                $texto = self::CANASTON_TEXTO;
            } else {
                $texto = 'Vaso ' . ((clone $entregados)->where('premio', 'like', 'Vaso %')->count() + 1);
            }

            $participantes = ($premio === self::CANASTON ? $sorteo->participantes()->paraCanaston() : $sorteo->participantes()->enJuego())
                ->orderBy('id')->get();

            if ($participantes->isEmpty()) {
                return null;
            }

            $ganador = $participantes[random_int(0, $participantes->count() - 1)];
            // Con su vaso ya ganado, se suma; y «sin avisar» de nuevo: el canastón tiene su propio mensaje
            $ganador->update(['premio' => filled($ganador->premio) ? $ganador->premio . ' + ' . $texto : $texto, 'gano_at' => now(), 'avisado_at' => null]);

            return ['ganador' => $ganador, 'premio' => $texto, 'participantes' => $participantes];
        });
    }

    /** Anula el último premio: el canastón solo, si además tenía su vaso (lo conserva); si no, lo único que ganó. */
    public static function anular(SorteoParticipante $ganador): string
    {
        $vaso = Str::before($ganador->premio, ' + ' . self::CANASTON_TEXTO);

        if ($ganador->ganoCanaston() && $vaso !== $ganador->premio) {
            // Su vaso ya estaba confirmado: no se le vuelve a escribir por él
            $ganador->update(['premio' => $vaso, 'sin_canaston' => true, 'avisado_at' => now()]);

            return self::CANASTON_TEXTO;
        }

        $ganador->update(['anulado_at' => now()]);

        return $ganador->premio;
    }

    /**
     * Salió y no contestó en el chat del live: el premio se sortea de nuevo y vuelve a la ruleta, porque solo salen los
     * ganadores. Si ya tenía su vaso, lo conserva. Falso si ya estaba confirmado (con su mensaje enviado).
     */
    public static function devolver(SorteoParticipante $salio): bool
    {
        $vaso = $salio->ganoCanaston() ? Str::before($salio->premio, self::CANASTON_TEXTO) : '';

        return SorteoParticipante::whereKey($salio->id)
            ->whereNotNull('gano_at')->whereNull('anulado_at')->whereNull('avisado_at')
            ->update($vaso !== ''
                ? ['premio' => Str::before($vaso, ' + '), 'avisado_at' => now()]
                : ['premio' => null, 'gano_at' => null]) === 1;
    }

    /** Le escribe al ganador, una sola vez, cuando el personal lo confirma: hasta ahí no le llega nada. */
    public static function avisar(SorteoParticipante $ganador, CloudApi $api): bool
    {
        if ($ganador->gano_at === null || $ganador->anulado_at !== null) {
            return false;
        }

        // Quien lo marca primero es el único que envía
        if (SorteoParticipante::whereKey($ganador->id)->whereNull('avisado_at')->update(['avisado_at' => now()]) === 0) {
            return true;
        }

        try {
            $api->enviarTexto($ganador->telefono, self::mensajeAlGanador($ganador));

            return true;
        } catch (Throwable $e) {
            SorteoParticipante::whereKey($ganador->id)->update(['avisado_at' => null]);
            Log::warning('WhatsApp: el aviso al ganador del sorteo no salió: ' . $e->getMessage());

            return false;
        }
    }

    public static function mensajeAlGanador(SorteoParticipante $ganador): string
    {
        if ($ganador->ganoCanaston()) {
            return "🎉 ¡Felicidades, {$ganador->nombre}! Usted ganó el CANASTÓN del sorteo navideño de Encarbox. 🧺\n\n"
                . 'Se lo llevamos a su domicilio, sin costo. Le escribiremos por aquí para coordinar la entrega. ¡Feliz Navidad! 🎄';
        }

        return "🎉 ¡Felicidades, {$ganador->nombre}! Usted ganó un VASO CON DISEÑO en el sorteo navideño de Encarbox. 🎁\n\n"
            . 'Puede recogerlo en ' . config('encarbox.negocio.direccion') . ' (' . config('encarbox.negocio.horario') . ')'
            . '. Muestre este mensaje al llegar. ¡Feliz Navidad! 🎄';
    }

    /** El celular de quien escribe, como lo guardan los paquetes (+591…). */
    private static function telefonoDe(WhatsappMensaje $mensaje): ?string
    {
        return Telefono::normalizar('+' . ltrim((string) $mensaje->telefono, '+'));
    }
}
