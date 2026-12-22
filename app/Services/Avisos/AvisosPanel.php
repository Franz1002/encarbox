<?php

namespace App\Services\Avisos;

use App\Filament\Pages\Casilleros;
use App\Models\Package;
use App\Models\User;
use App\Models\WhatsappMensaje;
use App\Notifications\AvisoPanel;
use App\Services\CobroDomicilio;
use App\Services\PedirRecojo;
use App\Services\SolicitudesPaquete;
use App\Services\SolicitudesVendedor;
use App\Services\WhatsApp\Conversaciones;
use App\Support\Horario;
use App\Support\Permisos;
use App\Support\PreferenciasAvisos;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification as AvisoFilament;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * La campana del panel, desde el 20 de noviembre, a pedido de Franz ("una notificación tipo Facebook, para no estar
 * revisando la conversación o el módulo de domicilios"): arriba, al lado de la cuenta, con el número de lo que falta ver.
 * - Lo mismo que llega al celular (AvisosCelular): un domicilio por cobrar, un comprobante, un cobro por vencer o
 *   vencido. Al momento, también de noche: con el sistema cerrado no suena nada, y al abrirlo está en la campana.
 * - Los mensajes de clientes que el sistema no contesta solo: uno por conversación, con el último que llegó.
 * - Desde el 20 de noviembre, los de la impresora de la oficina (AvisosImpresora): se desconectó, un ticket no salió o
 *   venció.
 * Cada persona que cobra tiene su campana, pero lo que alguien ya atendió (le cobró, confirmó el pago, abrió la
 * conversación…) se apaga solo para todos (apagarResueltos): el número es lo que falta hacer. Con el sistema abierto,
 * cada aviso nuevo sale además flotando en la esquina, con "Ver" y un sonido (public/js/campana.js).
 *
 * Se guardan en la tabla de la campana de Filament (notifications), con la forma que ella entiende y, aparte, "aviso":
 * de qué es (el tipo, el paquete y su referencia, o el celular), para saber cuándo quedó resuelto.
 */
final class AvisosPanel
{
    /**
     * Los de un paquete son los mismos del celular (AvisosCelular::TIPOS); "mensaje" va también al celular desde el 30
     * de noviembre (AvisosCelular::alMensaje); los de la impresora (AvisosImpresora::TIPOS) son solo de la campana.
     */
    public const TIPOS = ['pedido', 'otra_vez', 'comprobante', 'por_vencer', 'vencido', 'mensaje', 'impresora', 'ticket_fallido', 'ticket_vencido', SolicitudesVendedor::AVISO, PedirRecojo::AVISO, PedirRecojo::AVISO_CANCELADO, SolicitudesPaquete::AVISO];

    /** Días que se guardan en la campana: después se borran solos. */
    public const DIAS = 30;

    /** Un aviso de hace más que esto ya no sale flotando ni suena: está en la campana, con su número. */
    public const MINUTOS_RECIENTE = 10;

    /** Lo que el cliente manda y alguien tiene que leer, en corto (AvisosPanel::queMando). */
    private const QUE_MANDO = [
        'image' => 'Mandó una foto.',
        'audio' => 'Mandó un audio.',
        'video' => 'Mandó un video.',
        'document' => 'Mandó un documento.',
        'sticker' => 'Mandó un sticker.',
        'location' => 'Mandó una ubicación.',
        'contacts' => 'Mandó un contacto.',
    ];

    /** ¿Esta persona tiene la campana? Quienes cobran, atienden Conversaciones o ven la impresora: administradores y caja. */
    public static function puedeVer(?User $usuario = null): bool
    {
        return Permisos::puede(Permisos::COBRAR, $usuario)
            || Permisos::puede(Permisos::CONVERSACIONES, $usuario)
            || AvisosImpresora::puedeVer($usuario);
    }

    // ── Crear ──────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Un aviso de un paquete para la campana de quienes cobran. Reemplaza a los que ese paquete tenía sin ver (el de
     * "vencido" al de "por vencer", el del comprobante a los del cobro): como en el celular, el nuevo es el que vale.
     * Nunca frena lo que se estaba haciendo.
     */
    public static function avisar(string $tipo, Package $paquete, ?string $referencia = null): void
    {
        try {
            if (! in_array($tipo, AvisosCelular::TIPOS, true)) {
                return;
            }

            // Solo a quienes quieren los de domicilios en su campana (Mi cuenta, PreferenciasAvisos)
            $usuarios = PreferenciasAvisos::filtrar(Permisos::quienesPueden(Permisos::COBRAR)->get(), 'campana', $tipo);

            if ($usuarios->isEmpty()) {
                return;
            }

            [$titulo, $cuerpo, $icono, $color] = self::delPaquete($tipo, $paquete);
            $url = route('filament.admin.pages.mapa-domicilios', ['paquete' => $paquete->getKey()], false);

            // En fila por paquete: dos avisos del mismo paquete a la vez (el comprobante y el cobro por vencer) no
            // quedan los dos; el segundo reemplaza al primero
            self::enFila('paquete-' . $paquete->getKey(), function () use ($usuarios, $paquete, $tipo, $titulo, $cuerpo, $icono, $color, $url, $referencia): void {
                self::darPorVistos(self::sinVer()->filter(fn (DatabaseNotification $n): bool => (int) (self::aviso($n)['paquete'] ?? 0) === (int) $paquete->getKey()));

                Notification::send($usuarios, new AvisoPanel(self::datos($titulo, $cuerpo, $icono, $color, $url, [
                    'tipo' => $tipo,
                    'paquete' => (int) $paquete->getKey(),
                    'referencia' => $referencia,
                ])));
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Un mensaje de un cliente que el sistema no atiende solo (un texto, una foto que no es un comprobante, un audio, una
     * ubicación que nadie pidió), para la campana de quienes atienden Conversaciones. Uno por conversación: si había uno
     * sin ver, lo reemplaza y cuenta cuántos van. Nunca frena lo que se estaba haciendo.
     */
    public static function mensaje(WhatsappMensaje $registro): void
    {
        try {
            $usuarios = PreferenciasAvisos::filtrar(Permisos::quienesPueden(Permisos::CONVERSACIONES)->get(), 'campana', 'mensaje');
            $telefono = (string) $registro->telefono;

            if ($usuarios->isEmpty() || $telefono === '') {
                return;
            }

            $contacto = Conversaciones::contacto($telefono);
            $quien = filled($contacto['nombre'] ?? null) ? Casilleros::nombreCorto((string) $contacto['nombre']) : (string) $contacto['numero'];
            $que = self::queMando($registro);
            $url = route('filament.admin.pages.whatsapp.conversaciones', ['tel' => $telefono], false);

            // En fila por conversación: si el cliente manda dos mensajes seguidos (Meta los trae en dos pedidos, a veces a
            // la vez), el segundo reemplaza al primero y la campana tiene uno solo, con la cuenta
            self::enFila('mensaje-' . $telefono, function () use ($usuarios, $telefono, $quien, $que, $url): void {
                $anteriores = self::sinVer()->filter(fn (DatabaseNotification $n): bool => (self::aviso($n)['tipo'] ?? null) === 'mensaje'
                    && (string) (self::aviso($n)['telefono'] ?? '') === $telefono);
                $cuantos = 1 + (int) $anteriores->max(fn (DatabaseNotification $n): int => (int) (self::aviso($n)['cuantos'] ?? 1));

                // El de antes se borra: el nuevo lo reemplaza, con el último mensaje y la cuenta
                if ($anteriores->isNotEmpty()) {
                    DatabaseNotification::query()->whereIn('id', $anteriores->pluck('id'))->delete();
                }

                Notification::send($usuarios, new AvisoPanel(self::datos(
                    'Mensaje de ' . $quien,
                    $cuantos > 1 ? "{$cuantos} mensajes. El último: {$que}" : $que,
                    'heroicon-o-chat-bubble-left-ellipsis',
                    'info',
                    $url,
                    ['tipo' => 'mensaje', 'telefono' => $telefono, 'cuantos' => $cuantos],
                )));
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    // ── Apagar lo resuelto ─────────────────────────────────────────────────────────────────────────────

    /**
     * Da por vistos, para todos, los avisos que alguien ya atendió: le cobraron, se confirmó el pago, se quitó el
     * domicilio, se entregó, abrieron la conversación… Lo pide cada página abierta (public/js/campana.js) y cada página
     * al cargar (PwaServiceProvider), así el número queda al día. Devuelve cuántos apagó.
     */
    public static function apagarResueltos(): int
    {
        $sinVer = self::sinVer();

        if ($sinVer->isEmpty()) {
            return 0;
        }

        $paquetes = Package::query()
            ->whereIn('id', $sinVer->map(fn (DatabaseNotification $n): int => (int) (self::aviso($n)['paquete'] ?? 0))->filter()->unique()->values())
            ->get()
            ->keyBy('id');
        $conversaciones = [];

        $resueltos = $sinVer->filter(function (DatabaseNotification $n) use ($paquetes, &$conversaciones): bool {
            $aviso = self::aviso($n);
            $tipo = (string) ($aviso['tipo'] ?? '');

            if ($tipo === 'mensaje') {
                $telefono = (string) ($aviso['telefono'] ?? '');

                return ! ($conversaciones[$telefono] ??= $telefono !== '' && Conversaciones::tieneSinLeer($telefono));
            }

            if (in_array($tipo, AvisosImpresora::TIPOS, true)) {
                return ! AvisosImpresora::sigueValiendo($aviso, $n);
            }

            // Una mala calificación: queda hasta que cada uno la ve (no hay nada que la resuelva sola)
            if ($tipo === \App\Services\Calificaciones::AVISO) {
                return false;
            }

            // Un error del sistema: se apaga cuando el superusuario lo da por resuelto
            if ($tipo === \App\Services\ErroresSistema::AVISO) {
                return ! \App\Services\ErroresSistema::sigueValiendo($aviso);
            }

            // Una solicitud de vendedor: se apaga cuando alguien la aprueba o la rechaza
            if ($tipo === SolicitudesVendedor::AVISO) {
                return ! SolicitudesVendedor::sigueValiendo($aviso);
            }

            // Un recojo que pidió un vendedor: se apaga cuando alguien elige quién va, o si se cancela o se recoge
            if (in_array($tipo, [PedirRecojo::AVISO, PedirRecojo::AVISO_CANCELADO], true)) {
                return ! PedirRecojo::sigueValiendo($aviso);
            }

            // Lo que pidió una vendedora sobre un paquete: se apaga cuando alguien le responde, o si lo cancela
            if ($tipo === SolicitudesPaquete::AVISO) {
                return ! SolicitudesPaquete::sigueValiendo($aviso);
            }

            $paquete = $paquetes->get((int) ($aviso['paquete'] ?? 0));

            // Un paquete que se borró, o un aviso que no se entiende, también se apaga
            return $paquete === null || ! AvisosCelular::sigueValiendo($tipo, $paquete, $aviso['referencia'] ?? null);
        });

        self::darPorVistos($resueltos);

        return $resueltos->count();
    }

    /** Borra los avisos de hace más de DIAS días (lo hace la página, de vez en cuando: CampanaController). */
    public static function olvidarViejos(): int
    {
        return DatabaseNotification::query()
            ->where('type', AvisoPanel::class)
            ->where('created_at', '<', now()->subDays(self::DIAS))
            ->delete();
    }

    // ── Para la página ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Para public/js/campana.js: cuántos avisos le faltan ver a esta persona (el número de la campana), cuántos se
     * apagaron ahora y los suyos sin ver de los últimos MINUTOS_RECIENTE minutos (como mucho 5, los más nuevos primero),
     * para que suenen y salgan flotando. La página lleva la cuenta de cuáles ya sonaron y cuáles ya salieron en ese
     * navegador, así no se repiten entre sus pestañas ni al cambiar de página. "alCelular": ese aviso sale también ahora
     * al celular (es de los del celular y la oficina está abierta): en un equipo que ya los recibe así, la página no
     * suena otra vez.
     *
     * @return array{sinVer: int, apagados: int, nuevos: list<array<string, mixed>>, ahora: string}
     */
    public static function paraLaPagina(User $usuario): array
    {
        $apagados = self::apagarResueltos();
        $abierto = Horario::abierto(now());

        $nuevos = $usuario->unreadNotifications()
            ->where('type', AvisoPanel::class)
            ->where('created_at', '>=', now()->subMinutes(self::MINUTOS_RECIENTE))
            ->limit(5)
            ->get()
            // "La impresora se desconectó" suena recién a los 20 segundos de creado: si lo creó la misma oficina al volver
            // el internet o al encender la PC (antes de que su ventana se conecte), para entonces ya se apagó solo
            ->reject(fn (DatabaseNotification $n): bool => (self::aviso($n)['tipo'] ?? null) === AvisosImpresora::DESCONECTADA
                && $n->created_at?->gt(now()->subSeconds(AvisosImpresora::SEGUNDOS_PARA_SONAR)))
            ->map(function (DatabaseNotification $n) use ($abierto, $usuario): array {
                $aviso = self::aviso($n);
                $tipo = (string) ($aviso['tipo'] ?? '');

                return [
                    'id' => (string) $n->getKey(),
                    'tipo' => $tipo,
                    'telefono' => $aviso['telefono'] ?? null,
                    'titulo' => (string) ($n->data['title'] ?? ''),
                    'cuerpo' => (string) ($n->data['body'] ?? ''),
                    'icono' => $n->data['icon'] ?? null,
                    'color' => $n->data['iconColor'] ?? null,
                    'url' => $aviso['url'] ?? null,
                    'creado' => $n->created_at?->toIso8601String(),
                    // Si esta persona los apagó en el celular (Mi cuenta), ahí no le llega: la página sí suena
                    'alCelular' => $abierto && AvisosCelular::vaAlCelular($tipo) && PreferenciasAvisos::quiere($usuario, 'celular', $tipo),
                ];
            })
            ->values()
            ->all();

        return [
            // Como la cuenta de la campana de Filament: todos los suyos sin ver
            'sinVer' => $usuario->unreadNotifications()->where('data->format', 'filament')->count(),
            'apagados' => $apagados,
            'nuevos' => $nuevos,
            // Si esta persona quiere que la campana suene (Mi cuenta): sin sonido, lo nuevo igual sale flotando
            'sonido' => PreferenciasAvisos::de($usuario)['sonido'],
            'ahora' => now()->toIso8601String(),
        ];
    }

    // ── Lo de adentro ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Hace $hacer en fila con los demás de la misma $clave (un candado de la caché, como Casilleros::enFila). Si la
     * espera pasa de 3 segundos, o la caché no sabe de candados o falla, lo hace igual: un aviso nunca se pierde ni se
     * traba por esto.
     */
    public static function enFila(string $clave, callable $hacer): void
    {
        $candado = null;

        try {
            if (Cache::getStore() instanceof LockProvider) {
                $candado = Cache::lock('campana-' . $clave, 10);
                $candado->block(3);
            }
        } catch (Throwable) {
            $candado = null;
        }

        try {
            $hacer();
        } finally {
            try {
                $candado?->release();
            } catch (Throwable) {
                // Se suelta solo a los 10 segundos
            }
        }
    }

    /**
     * Un aviso suelto, sin paquete ni conversación (los de la impresora: AvisosImpresora), para la campana de $usuarios.
     * $aviso dice de qué es (al menos "tipo"), para saber después cuándo quedó resuelto.
     *
     * @param  \Illuminate\Support\Collection<int, User>  $usuarios
     */
    public static function publicar(\Illuminate\Support\Collection $usuarios, string $titulo, string $cuerpo, string $icono, string $color, string $url, array $aviso): void
    {
        // Solo a quienes quieren ese grupo de avisos en su campana (Mi cuenta, PreferenciasAvisos)
        $usuarios = PreferenciasAvisos::filtrar($usuarios, 'campana', (string) ($aviso['tipo'] ?? ''));

        if ($usuarios->isNotEmpty()) {
            Notification::send($usuarios, new AvisoPanel(self::datos($titulo, $cuerpo, $icono, $color, $url, $aviso)));
        }
    }

    /** Los avisos de ese tipo que alguien todavía no vio, de todas las personas (para reemplazarlos por uno nuevo). */
    public static function sinVerDe(string $tipo): Collection
    {
        return self::sinVer()->filter(fn (DatabaseNotification $n): bool => (self::aviso($n)['tipo'] ?? null) === $tipo)->values();
    }

    /** Los avisos de ese tipo de hoy, vistos o no, de todas las personas. */
    public static function deHoy(string $tipo): Collection
    {
        return DatabaseNotification::query()
            ->where('type', AvisoPanel::class)
            ->where('created_at', '>=', now()->startOfDay())
            ->get(['id', 'data', 'notifiable_id', 'notifiable_type', 'read_at'])
            ->filter(fn (DatabaseNotification $n): bool => (self::aviso($n)['tipo'] ?? null) === $tipo)
            ->values();
    }

    /**
     * Cambia lo que dice un aviso que ya está en la campana de alguien, sin crear otro. Con $deNuevo, figura sin ver otra
     * vez y pasa al frente (created_at, ahora): Filament lo sube arriba con "hace un momento" y la página lo recibe como
     * nuevo, pero lo reconoce por su id: donde ya sonó o salió flotando no lo repite (public/js/campana.js), y en el
     * navegador que no lo oyó, suena. Sin $deNuevo solo cambia el texto (lo que queda de un aviso agrupado).
     */
    public static function actualizar(DatabaseNotification $aviso, string $titulo, string $cuerpo, string $icono, string $color, string $url, array $deQue, bool $deNuevo = false): void
    {
        $aviso->forceFill(['data' => self::datos($titulo, $cuerpo, $icono, $color, $url, $deQue)]
            + ($deNuevo ? ['read_at' => null, 'created_at' => now()] : []))->save();
    }

    /** Borra esos avisos (el nuevo que los reemplaza lleva todo lo de ellos). */
    public static function borrar(\Illuminate\Support\Collection $avisos): void
    {
        if ($avisos->isNotEmpty()) {
            DatabaseNotification::query()->whereIn('id', $avisos->pluck('id'))->delete();
        }
    }

    /** Los avisos de la campana que alguien todavía no vio, de todas las personas: son pocos (lo de cada día). */
    private static function sinVer(): Collection
    {
        return DatabaseNotification::query()
            ->where('type', AvisoPanel::class)
            ->whereNull('read_at')
            ->get(['id', 'data', 'notifiable_id', 'notifiable_type']);
    }

    /** @param  \Illuminate\Support\Collection<int, DatabaseNotification>  $avisos */
    private static function darPorVistos(\Illuminate\Support\Collection $avisos): void
    {
        if ($avisos->isNotEmpty()) {
            DatabaseNotification::query()->whereIn('id', $avisos->pluck('id'))->whereNull('read_at')->update(['read_at' => now()]);
        }
    }

    /** @return array<string, mixed> de qué es el aviso */
    public static function aviso(DatabaseNotification $notificacion): array
    {
        $datos = $notificacion->data;

        return is_array($datos) && is_array($datos['aviso'] ?? null) ? $datos['aviso'] : [];
    }

    /**
     * Lo que guarda la campana: el aviso como lo entiende Filament ("Ver" lo da por visto para quien lo toca) y, aparte,
     * de qué es. El título y el texto van escapados: Filament los muestra como HTML (limpio, pero deja pasar un enlace),
     * y el texto de un mensaje lo escribe el cliente. Así se ve tal cual lo escribió, nunca como un enlace o un formato.
     *
     * @return array<string, mixed>
     */
    private static function datos(string $titulo, string $cuerpo, string $icono, string $color, string $url, array $aviso): array
    {
        return AvisoFilament::make()
            ->title(e($titulo))
            ->body(e($cuerpo))
            ->icon($icono)
            ->iconColor($color)
            ->actions([Action::make('ver')->label('Ver')->url($url)->markAsRead()])
            ->getDatabaseMessage() + ['aviso' => $aviso + ['url' => $url]];
    }

    /**
     * El aviso de un paquete, para el personal (de "tú"), con el nombre corto del cliente y el número del paquete.
     *
     * @return array{0: string, 1: string, 2: string, 3: string} título, texto, ícono y color
     */
    private static function delPaquete(string $tipo, Package $paquete): array
    {
        $quien = Casilleros::nombreCorto((string) $paquete->destinatario_nombre) . " ({$paquete->codigo})";
        $total = CobroDomicilio::bs(CobroDomicilio::total($paquete));

        return match ($tipo) {
            'pedido' => ['Domicilio por cobrar', "{$quien} pidió la entrega a domicilio y ya mandó su ubicación.", 'heroicon-o-map-pin', 'warning'],
            'otra_vez' => ['Domicilio por cobrar', "{$quien} volvió a pedir la entrega a domicilio: envíale un cobro nuevo.", 'heroicon-o-arrow-path', 'warning'],
            'comprobante' => ['Llegó un comprobante', "{$quien} mandó su comprobante de {$total}: mira el banco y confirma el pago.", 'heroicon-o-banknotes', 'success'],
            'por_vencer' => ['Cobro por vencer', "{$quien} lleva " . CobroDomicilio::HORAS_PARA_AVISAR . " horas sin pagar los {$total}: vence "
                . AvisosCelular::hora(Carbon::parse($paquete->domicilio_vence_at)) . '.', 'heroicon-o-clock', 'warning'],
            'vencido' => ['Cobro vencido', "{$quien} no pagó los {$total} en " . CobroDomicilio::HORAS_PARA_PAGAR
                . ' horas: vuelve a cobrarle o quita el domicilio.', 'heroicon-o-exclamation-triangle', 'danger'],
        };
    }

    /** Lo que mandó el cliente, en corto: el texto entre comillas, o qué fue ("Mandó una foto."). */
    public static function queMando(WhatsappMensaje $mensaje): string
    {
        $tipo = (string) $mensaje->tipo;

        if ($tipo === 'text') {
            return '«' . Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $mensaje->contenido)), 90) . '»';
        }

        return self::QUE_MANDO[$tipo] ?? 'Mandó un mensaje.';
    }
}
