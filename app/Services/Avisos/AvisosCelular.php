<?php

namespace App\Services\Avisos;

use App\Support\Demo;
use App\Filament\Pages\Casilleros;
use App\Jobs\AvisarAlCelular;
use App\Jobs\AvisarMensajeAlCelular;
use App\Models\Package;
use App\Models\SuscripcionAvisos;
use App\Models\User;
use App\Models\WhatsappMensaje;
use App\Models\WhatsappVisto;
use App\Services\CobroDomicilio;
use App\Services\WhatsApp\Conversaciones;
use App\Support\Domicilio;
use App\Support\EstadoDomicilio;
use App\Support\Navegador;
use App\Support\Permisos;
use App\Support\PreferenciasAvisos;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Los avisos al celular de quienes cobran (administradores y caja), desde el 19 de noviembre, a pedido de Franz:
 * - "Domicilio por cobrar": el cliente pidió la entrega a domicilio por WhatsApp (ya mandó su ubicación y su
 *   referencia), o la volvió a pedir después de un cobro vencido o de un "no estaba";
 * - "Llegó un comprobante": el cliente mandó la foto o el PDF de su pago: hay que mirar el banco y confirmarlo;
 * - "Cobro por vencer": 23 horas sin pago, como el aviso del mapa;
 * - "Cobro vencido": a las 24 horas, cuando el cobro pasa solo a "Pago vencido" (antes pasaba recién al abrir el mapa);
 * - "Mensaje de Dayana Q.", desde el 30 de noviembre: un cliente escribió al WhatsApp del sistema y el sistema no lo
 *   atiende solo (el mismo mensaje que va a la campana). Al tocarlo se abre Conversaciones en ese chat
 *   (AvisarMensajeAlCelular).
 *
 * Cada aviso es un trabajo de la cola (App\Jobs\AvisarAlCelular): los del cobro se programan al cobrar, para la hora
 * en que les toca, y en el hosting los atiende la tarea de cada minuto (no hace falta otra). Cuando le llega su hora,
 * el trabajo mira si todavía hace falta (si ya pagó, si ya le cobraron, no se manda nada). Con la oficina cerrada no
 * suena: espera la apertura (App\Support\Horario) y entonces vuelve a mirar. Tocar el aviso abre el Mapa de
 * domicilios en ese paquete.
 *
 * Cada persona los activa en "Mi cuenta", en cada celular (o computadora) donde los quiera; el repartidor no los
 * recibe. El protocolo (el cifrado y la firma) está en WebPush.
 */
final class AvisosCelular
{
    /** Los de un paquete. pedido y otra_vez: domicilio por cobrar; comprobante; por_vencer y vencido: el cobro. */
    public const TIPOS = ['pedido', 'otra_vez', 'comprobante', 'por_vencer', 'vencido'];

    /** El de un mensaje de un cliente (AvisarMensajeAlCelular), aparte de los de un paquete. */
    public const MENSAJE = 'mensaje';

    /** Cuánto se recuerda el último mensaje de cada conversación que pidió aviso: avisa solo ese, con la cuenta. */
    private const HORAS_ULTIMO_MENSAJE = 48;

    /** ¿Este aviso de la campana sale también al celular? Los de un paquete y, desde el 30 de noviembre, los mensajes. */
    public static function vaAlCelular(string $tipo): bool
    {
        return in_array($tipo, self::TIPOS, true) || $tipo === self::MENSAJE;
    }

    /** Como mucho, cuántos equipos con avisos tiene una persona: al pasarse, se quita el que hace más que no se usa. */
    public const MAXIMO_EQUIPOS = 10;

    /** ¿Esta persona recibe los avisos? Quienes cobran: administradores y caja, con la cuenta activa. */
    public static function puedeRecibir(?User $usuario = null): bool
    {
        // En la demo no se activan: varias personas entran con la misma cuenta y les llegarían a todas. Lo mismo va
        // a la campana (App\Support\Demo)
        if (Demo::activo()) {
            return false;
        }

        return Permisos::puede(Permisos::COBRAR, $usuario);
    }

    /** Lo que la página necesita para activar los avisos en el navegador (public/js/avisos-celular.js). */
    public static function paraLaPagina(): array
    {
        return [
            'clave' => WebPush::clavePublica(),
            'guardar' => route('filament.admin.avisos.guardar'),
            'quitar' => route('filament.admin.avisos.quitar'),
            'probar' => route('filament.admin.avisos.probar'),
        ];
    }

    // ── Cuándo avisar ──────────────────────────────────────────────────────────────────────────────────────

    /** Al cobrar: los avisos de las 23 y de las 24 horas, cada uno para su hora. Un cobro nuevo deja sin efecto los de antes. */
    public static function alCobrar(Package $paquete): void
    {
        if ($paquete->domicilio_vence_at === null) {
            return;
        }

        $vence = Carbon::parse($paquete->domicilio_vence_at);
        $cobro = (string) $vence->getTimestamp();

        self::programar('por_vencer', $paquete, $cobro, $vence->copy()->subHours(CobroDomicilio::HORAS_PARA_PAGAR - CobroDomicilio::HORAS_PARA_AVISAR));
        self::programar('vencido', $paquete, $cobro, $vence);
    }

    /** Lo que llega por WhatsApp: el pedido de un domicilio ("pedido" u "otra_vez") o un comprobante ("comprobante"). */
    public static function avisar(string $tipo, Package $paquete): void
    {
        $comprobante = $tipo === 'comprobante' && $paquete->domicilio_comprobante_at !== null
            ? (string) Carbon::parse($paquete->domicilio_comprobante_at)->getTimestamp()
            : null;

        // En la campana del panel, ya (AvisosPanel); al celular, por la cola
        AvisosPanel::avisar($tipo, $paquete, $comprobante);
        self::programar($tipo, $paquete, $comprobante, null);
    }

    /**
     * Deja el aviso en la cola, para ahora o para $cuando. $referencia: el cobro (cuándo vence) o el comprobante (cuándo
     * llegó) al que se refiere: si cambió cuando le toque, el aviso ya no vale. Nunca frena lo que se estaba haciendo.
     */
    private static function programar(string $tipo, Package $paquete, ?string $referencia, ?CarbonInterface $cuando): void
    {
        try {
            $trabajo = AvisarAlCelular::dispatch($tipo, (int) $paquete->getKey(), $referencia, ($cuando ?? now())->toIso8601String());

            if ($cuando !== null && $cuando->isFuture()) {
                $trabajo->delay($cuando);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Un mensaje de un cliente que el sistema no atiende solo (el mismo que va a la campana, AvisosPanel::mensaje): su
     * aviso al celular, por la cola. Se anota cuál es el último de esa conversación: si el cliente manda varios
     * seguidos, avisa solo el último, con la cuenta (en el hosting la cola corre cada minuto: como mucho uno por
     * minuto por conversación). Nunca frena lo que se estaba haciendo.
     */
    public static function alMensaje(WhatsappMensaje $registro): void
    {
        try {
            $telefono = (string) $registro->telefono;

            if ($telefono === '' || Demo::activo()) {
                return;
            }

            Cache::put(self::claveUltimoMensaje($telefono), (int) $registro->getKey(), now()->addHours(self::HORAS_ULTIMO_MENSAJE));
            AvisarMensajeAlCelular::dispatch($telefono, (int) $registro->getKey());
        } catch (Throwable $e) {
            report($e);
        }
    }

    // ── Al llegar su hora (lo usa el trabajo de la cola) ─────────────────────────────────────────────────

    /** ¿Todavía hace falta este aviso? Si ya se resolvió (le cobraron, pagó, se quitó el domicilio), no. */
    public static function sigueValiendo(string $tipo, Package $paquete, ?string $referencia): bool
    {
        if (! $paquete->domicilio || $paquete->estado !== 'pendiente') {
            return false;
        }

        return match ($tipo) {
            'pedido', 'otra_vez' => EstadoDomicilio::de($paquete) === 'solicitado',
            'comprobante' => CobroDomicilio::puedeConfirmar($paquete)
                && $paquete->domicilio_comprobante_at !== null
                && ($referencia === null || self::mismoComprobante($paquete, (int) $referencia)),
            'por_vencer', 'vencido' => CobroDomicilio::alerta($paquete) === $tipo
                && (string) Carbon::parse($paquete->domicilio_vence_at)->getTimestamp() === $referencia,
            default => false,
        };
    }

    /**
     * ¿Todavía hace falta el aviso de este mensaje? No, si el cliente mandó otro después (avisa ese, con la cuenta) o si
     * alguien ya leyó la conversación (abrirla, responder o tenerla a la vista, Conversaciones::marcarVista). Si la
     * caché se vació mientras tanto (`optimize:clear`), se avisa igual: mejor uno de más que ninguno.
     */
    public static function mensajeSigueValiendo(string $telefono, WhatsappMensaje $mensaje): bool
    {
        if ((string) $mensaje->telefono !== $telefono || $mensaje->direccion !== 'entrante') {
            return false;
        }

        $ultimo = Cache::get(self::claveUltimoMensaje($telefono));

        if ($ultimo !== null && (int) $ultimo !== (int) $mensaje->getKey()) {
            return false;
        }

        // Sin leer es lo que llegó después de la última vez que alguien vio la conversación, como en Conversaciones
        $visto = WhatsappVisto::query()->where('telefono', $telefono)->value('visto_at');

        return $visto === null || Carbon::parse($visto)->lt($mensaje->created_at);
    }

    /**
     * ¿El comprobante que espera es el del aviso? El aviso lleva cuándo llegó ($llego). Si el cliente mandó otra foto
     * después (dos fotos seguidas, o una mejor), es el mismo comprobante: el paquete guarda la hora de la última, que
     * es más nueva. Un cobro nuevo después del aviso ya es otra cosa: borra el comprobante, y el que llegue es de ese
     * cobro, con su propio aviso.
     */
    private static function mismoComprobante(Package $paquete, int $llego): bool
    {
        $cobro = $paquete->domicilio_cobrado_at !== null ? Carbon::parse($paquete->domicilio_cobrado_at)->getTimestamp() : null;

        return Carbon::parse($paquete->domicilio_comprobante_at)->getTimestamp() >= $llego
            && ($cobro === null || $cobro <= $llego);
    }

    /**
     * Los equipos con avisos de quienes cobran hoy (una cuenta desactivada, o que pasó a repartidor, no recibe). Con
     * $tipo, solo de quienes quieren ese aviso en el celular (Mi cuenta, PreferenciasAvisos).
     */
    public static function equiposDeQuienesCobran(?string $tipo = null): Collection
    {
        if (Demo::activo()) {
            return new Collection();
        }

        $usuarios = Permisos::quienesPueden(Permisos::COBRAR)->get();

        if ($tipo !== null) {
            $usuarios = PreferenciasAvisos::filtrar($usuarios, 'celular', $tipo);
        }

        return SuscripcionAvisos::query()
            ->whereIn('user_id', $usuarios->modelKeys())
            ->get();
    }

    /**
     * El aviso tal como se ve en el celular, para el personal (de "tú"). $tarde: llega al abrir la oficina, después de
     * pasar: dice cuándo pasó.
     *
     * @return array{datos: array{titulo: string, cuerpo: string, url: string, etiqueta: string}, tema: string}
     */
    public static function mensaje(string $tipo, Package $paquete, CarbonInterface $ocurrio, bool $tarde = false): array
    {
        $quien = Casilleros::nombreCorto((string) $paquete->destinatario_nombre) . " ({$paquete->codigo})";
        $total = CobroDomicilio::bs(CobroDomicilio::total($paquete));

        [$titulo, $cuerpo] = match ($tipo) {
            'pedido' => ['Domicilio por cobrar', "{$quien} pidió la entrega a domicilio y ya mandó su ubicación. Cóbrale desde el Mapa de domicilios."],
            'otra_vez' => ['Domicilio por cobrar', "{$quien} volvió a pedir la entrega a domicilio. Envíale un cobro nuevo desde el Mapa de domicilios."],
            'comprobante' => ['Llegó un comprobante', "{$quien} mandó su comprobante de {$total}. Mira el banco y confirma el pago en el Mapa de domicilios."],
            'por_vencer' => ['Cobro por vencer', "{$quien} lleva " . CobroDomicilio::HORAS_PARA_AVISAR . " horas sin pagar los {$total}: el cobro vence "
                . self::hora(Carbon::parse($paquete->domicilio_vence_at)) . '.'],
            'vencido' => ['Cobro vencido', "{$quien} no pagó los {$total} en " . CobroDomicilio::HORAS_PARA_PAGAR
                . ' horas. Vuelve a cobrarle o quita el domicilio en el Mapa de domicilios.'],
        };

        // Todos empiezan con el nombre del cliente: "Ayer a las 22:14, María F. (ENB-…) mandó…"
        if ($tarde) {
            $cuerpo = self::cuando($ocurrio) . ', ' . $cuerpo;
        }

        return [
            'datos' => [
                'titulo' => $titulo,
                'cuerpo' => $cuerpo,
                'url' => route('filament.admin.pages.mapa-domicilios', ['paquete' => $paquete->getKey()], false),
                // Con la misma etiqueta, el aviso nuevo de un paquete reemplaza al anterior en el celular
                'etiqueta' => 'paquete-' . $paquete->getKey(),
            ],
            'tema' => 'paquete-' . $paquete->getKey(),
        ];
    }

    /**
     * El aviso de un mensaje tal como se ve en el celular: «Mensaje de Dayana Q.» y lo que mandó, como en la campana
     * (con varios sin leer, «3 mensajes. El último: …»). $tarde: llega al abrir la oficina: dice cuándo escribió. Con
     * la misma etiqueta, el aviso nuevo de una conversación reemplaza al de antes.
     *
     * @return array{datos: array{titulo: string, cuerpo: string, url: string, etiqueta: string}, tema: string}
     */
    public static function deMensaje(string $telefono, WhatsappMensaje $mensaje, bool $tarde = false): array
    {
        $contacto = Conversaciones::contacto($telefono);
        $quien = filled($contacto['nombre'] ?? null)
            ? Casilleros::nombreCorto((string) $contacto['nombre'])
            : (string) ($contacto['numero'] ?? $telefono);
        $que = AvisosPanel::queMando($mensaje);
        $cuantos = Conversaciones::cuantosSinLeer($telefono);
        $cuerpo = $cuantos > 1 ? "{$cuantos} mensajes. El último: {$que}" : $que;

        if ($tarde) {
            $cuerpo = self::cuando(Carbon::parse($mensaje->created_at)) . ': ' . $cuerpo;
        }

        return [
            'datos' => [
                'titulo' => 'Mensaje de ' . $quien,
                'cuerpo' => $cuerpo,
                'url' => route('filament.admin.pages.whatsapp.conversaciones', ['tel' => $telefono], false),
                'etiqueta' => 'mensaje-' . $telefono,
            ],
            'tema' => 'mensaje-' . $telefono,
        ];
    }

    /** Manda un aviso a esos equipos y anota cómo le fue a cada uno. Devuelve a cuántos llegó. */
    public static function mandar(array $aviso, Collection $equipos): int
    {
        $llegaron = 0;

        foreach ($equipos as $equipo) {
            $resultado = WebPush::enviar($equipo, $aviso['datos'], $aviso['tema'] ?? null);
            self::anotar($equipo, $resultado);

            if ($resultado['resultado'] === 'ok') {
                $llegaron++;
            }
        }

        return $llegaron;
    }

    // ── Los equipos de cada persona (Mi cuenta) ──────────────────────────────────────────────────────────

    /**
     * Anota (o pone al día) el equipo de esta persona. Si ese navegador era de otra persona (un celular que se presta),
     * pasa a ser de esta: los avisos le llegan a quien lo usa ahora.
     */
    public static function guardar(User $usuario, string $endpoint, string $p256dh, string $auth, ?string $agente): void
    {
        SuscripcionAvisos::query()->upsert([[
            'user_id' => $usuario->getKey(),
            'endpoint' => $endpoint,
            'huella' => SuscripcionAvisos::huellaDe($endpoint),
            'p256dh' => $p256dh,
            'auth' => $auth,
            'equipo' => mb_substr(Navegador::resumen($agente), 0, 80),
            'error' => null,
            'fallos' => 0,
        ]], ['huella'], ['user_id', 'endpoint', 'p256dh', 'auth', 'equipo', 'error', 'fallos']);

        // Como mucho MAXIMO_EQUIPOS por persona: se quitan los que hace más que no se ponen al día
        $sobran = SuscripcionAvisos::query()
            ->where('user_id', $usuario->getKey())
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->pluck('id')
            ->slice(self::MAXIMO_EQUIPOS);

        if ($sobran->isNotEmpty()) {
            SuscripcionAvisos::query()->whereKey($sobran->all())->delete();
        }
    }

    /** Quita los avisos de ese navegador (lo pide quien lo tiene en la mano, con "Desactivar"). */
    public static function quitar(string $endpoint): void
    {
        SuscripcionAvisos::query()->where('huella', SuscripcionAvisos::huellaDe($endpoint))->delete();
    }

    /**
     * Un aviso de prueba a ese equipo, en el momento (aunque la oficina esté cerrada: lo pidió la persona).
     * quitado: el servicio dijo que ese navegador ya no recibe avisos (se borró aquí, y la página lo apaga allá).
     *
     * @return array{ok: bool, error: ?string, quitado: bool}
     */
    public static function probar(User $usuario, string $endpoint): array
    {
        $equipo = SuscripcionAvisos::query()
            ->where('huella', SuscripcionAvisos::huellaDe($endpoint))
            ->where('user_id', $usuario->getKey())
            ->first();

        if ($equipo === null) {
            // La página lo anota a nombre de quien prueba justo antes: si igual no está, algo falló al anotarlo
            return ['ok' => false, 'error' => 'Este equipo no tiene los avisos activados a tu nombre. Desactívalos y actívalos de nuevo.', 'quitado' => false];
        }

        $resultado = WebPush::enviar($equipo, [
            'titulo' => 'Avisos de Encarbox',
            'cuerpo' => 'Así te llegan los avisos de los cobros, los comprobantes, los domicilios por cobrar y los mensajes de clientes.',
            'url' => route('filament.admin.auth.profile', [], false),
            'etiqueta' => 'prueba',
        ], 'prueba');
        self::anotar($equipo, $resultado);

        return match ($resultado['resultado']) {
            'ok' => ['ok' => true, 'error' => null, 'quitado' => false],
            'ya_no_existe' => ['ok' => false, 'error' => 'El servicio de avisos ya no reconoce este navegador. Actívalos de nuevo.', 'quitado' => true],
            default => ['ok' => false, 'error' => $resultado['detalle'] ?? 'No se pudo enviar.', 'quitado' => false],
        };
    }

    /** Cómo le fue al último aviso de un equipo: se ve en "Mi cuenta". Si el navegador ya no lo recibe, se quita. */
    private static function anotar(SuscripcionAvisos $equipo, array $resultado): void
    {
        try {
            if ($resultado['resultado'] === 'ok') {
                $equipo->forceFill(['enviado_at' => now(), 'error' => null, 'fallos' => 0])->save();

                return;
            }

            // Sin la dirección (que es casi una clave): de qué servicio y de quién
            Log::warning('Avisos: no llegó a ' . ($equipo->equipo ?: 'un equipo') . ' de la cuenta ' . $equipo->user_id
                . ' (' . (parse_url((string) $equipo->endpoint, PHP_URL_HOST) ?: 'sin dirección') . '): '
                . ($resultado['detalle'] ?? 'sin detalle'));

            if ($resultado['resultado'] === 'ya_no_existe') {
                $equipo->delete();

                return;
            }

            $equipo->forceFill([
                'error' => mb_substr((string) $resultado['detalle'], 0, 200),
                'fallos' => min(255, (int) $equipo->fallos + 1),
            ])->save();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** "a las 14:52" si es hoy; si no, "mañana a las 8:30" o "el 21 de noviembre a las 9:10". También para la campana. */
    public static function hora(CarbonInterface $momento): string
    {
        return match (true) {
            $momento->isToday() => 'a las ' . $momento->format('H:i'),
            $momento->isTomorrow() => 'mañana a las ' . $momento->format('H:i'),
            default => 'el ' . Domicilio::fechaLegible($momento) . ' a las ' . $momento->format('H:i'),
        };
    }

    private static function claveUltimoMensaje(string $telefono): string
    {
        return 'avisos.celular.mensaje.' . $telefono;
    }

    /** "Hoy a las 6:40", "Ayer a las 22:14" o "El 14 de noviembre a las 18:30": cuándo pasó lo que se avisa tarde. */
    private static function cuando(CarbonInterface $momento): string
    {
        return match (true) {
            $momento->isToday() => 'Hoy a las ' . $momento->format('H:i'),
            $momento->isYesterday() => 'Ayer a las ' . $momento->format('H:i'),
            default => 'El ' . Domicilio::fechaLegible($momento) . ' a las ' . $momento->format('H:i'),
        };
    }
}
