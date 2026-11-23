<?php

namespace App\Services\Avisos;

use App\Models\Impresion;
use App\Models\User;
use App\Services\ColaImpresion;
use App\Support\Horario;
use App\Support\Permisos;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Los avisos de la impresora de la oficina en la campana del panel (AvisosPanel), desde el 20 de noviembre, a pedido de
 * Franz, para administradores y caja (Permisos::IMPRESORA), con la impresión en espera encendida (ColaImpresion):
 * - "La impresora se desconectó": con la oficina abierta, la PC de la oficina dejó de preguntar hace más de 2 minutos,
 *   después de haberse conectado ese día, y no en la última media hora antes de cerrar (es cuando apagan la PC). Si se
 *   vuelve a desconectar al rato (una racha: el corte anterior terminó hace menos de 30 minutos), el mismo aviso cambia
 *   («otra vez», cuántas van) y vuelve a figurar sin ver, sin volver a sonar donde ya sonó. Se apaga solo cuando la PC
 *   vuelve a preguntar o al cerrar la oficina.
 * - "Un ticket no salió": Windows no lo aceptó 5 veces (ColaImpresion::INTENTOS).
 * - "Un ticket venció": esperó más de 3 horas (los talones, 7 días) y ya no va a salir solo.
 * Los de tickets van agrupados, como los mensajes de una conversación ("No salieron 3 tickets"), pero uno nuevo de la
 * misma racha no vuelve a sonar: cambia el aviso que la persona todavía no vio. Se apagan cuando ninguno sigue así (se
 * volvió a imprimir o se quitó, en la página "Impresora"). No van al celular.
 * - Desde el 23 de noviembre, lo que Windows ve en la impresora con la PC conectada (WINDOWS): tickets que se quedan en
 *   su cola más de 2 minutos, sin conexión, sin papel, la tapa abierta o atascada, o que no está instalada.
 */
final class AvisosImpresora
{
    public const DESCONECTADA = 'impresora';

    public const FALLIDO = 'ticket_fallido';

    public const VENCIDO = 'ticket_vencido';

    /**
     * La PC pregunta bien, pero Windows dice que la impresora no anda (ColaImpresion::problemaDeWindows, desde el 23 de
     * noviembre): los tickets se quedan en su cola, está sin conexión, sin papel o no está instalada.
     */
    public const WINDOWS = 'impresora_windows';

    public const TIPOS = [self::DESCONECTADA, self::FALLIDO, self::VENCIDO, self::WINDOWS];

    /** Minutos sin noticias de la PC de la oficina, con la oficina abierta, para avisar que se desconectó. */
    public const MINUTOS_PARA_AVISAR = 2;

    /** Si deja de responder en esta última parte del día, no se avisa: es cuando apagan la PC para cerrar. */
    public const MINUTOS_ANTES_DE_CERRAR = 30;

    /** Un corte que empieza menos de esto después de que terminó el anterior es la misma racha: no vuelve a sonar. */
    public const MINUTOS_DE_RACHA = 30;

    /**
     * "Se desconectó" suena recién a los 20 segundos de creado (AvisosPanel::paraLaPagina): si lo creó la misma oficina al
     * volver el internet o al encender la PC, para entonces su ventana ya se conectó y el aviso se apagó.
     */
    public const SEGUNDOS_PARA_SONAR = 20;

    /** ¿Esta persona ve el estado de la impresora y sus avisos? Solo con la impresión en espera encendida. */
    public static function puedeVer(?User $usuario = null): bool
    {
        return ColaImpresion::activa() && Permisos::puede(Permisos::IMPRESORA, $usuario);
    }

    /**
     * Lo que corre cada vez que la campana pregunta y al cargar cada página: vence lo que esperó demasiado (una vez por
     * minuto, aunque la PC esté desconectada) y avisa si la impresora se desconectó. Nunca frena lo que se estaba haciendo.
     */
    public static function revisar(): void
    {
        try {
            if (! ColaImpresion::activa()) {
                return;
            }

            if (Cache::add('impresion.vencer', true, 60)) {
                ColaImpresion::vencer();
                ColaImpresion::limpiar();
            }

            self::revisarWindows();

            if (! self::caida()) {
                return;
            }

            // Un aviso por corte: la referencia es la última vez que preguntó. Dos páginas a la vez no lo repiten
            $ultima = ColaImpresion::ultimaConsulta();
            $referencia = (string) $ultima->getTimestamp();

            if (! Cache::add('impresion.aviso.' . $referencia, true, now()->addDay())) {
                return;
            }

            AvisosPanel::enFila('impresora-' . self::DESCONECTADA, function () use ($ultima, $referencia): void {
                $hoy = AvisosPanel::deHoy(self::DESCONECTADA);
                $veces = 1 + (int) $hoy->max(fn (DatabaseNotification $n): int => (int) (AvisosPanel::aviso($n)['veces'] ?? 1));

                // ¿La misma racha? El corte anterior (el del último aviso de hoy) terminó hace menos de MINUTOS_DE_RACHA
                $anterior = (int) $hoy->max(fn (DatabaseNotification $n): int => (int) (AvisosPanel::aviso($n)['referencia'] ?? 0));
                $termino = ColaImpresion::finDelCorte($anterior);
                $deLaRacha = $termino !== null && $termino->gt(now()->subMinutes(self::MINUTOS_DE_RACHA))
                    ? $hoy->filter(fn (DatabaseNotification $n): bool => (int) (AvisosPanel::aviso($n)['referencia'] ?? 0) === $anterior)
                    : collect();

                $titulo = $veces === 1 ? 'La impresora se desconectó' : 'La impresora se desconectó otra vez';
                $cuerpo = 'La PC de la oficina dejó de responder ' . ColaImpresion::cuando($ultima)
                    . ($veces > 1 ? " (es la {$veces}.ª vez hoy)" : '')
                    . '. Lo que pidas imprimir espera y sale solo cuando vuelva. En la oficina: revisa que la PC esté encendida y '
                    . 'con internet, y que la ventana «Impresora de Encarbox» esté abierta (puede estar minimizada, abajo en la barra de tareas).';
                $deQue = ['tipo' => self::DESCONECTADA, 'referencia' => $referencia, 'veces' => $veces];

                // En una racha, el mismo aviso vuelve sin ver y al frente; si no, uno nuevo (que suena)
                foreach ($deLaRacha as $aviso) {
                    AvisosPanel::actualizar($aviso, $titulo, $cuerpo, 'heroicon-o-printer', 'danger', self::url(), $deQue, deNuevo: true);
                }

                AvisosPanel::publicar(
                    Permisos::quienesPueden(Permisos::IMPRESORA)->whereNotIn('users.id', $deLaRacha->pluck('notifiable_id'))->get(),
                    $titulo, $cuerpo, 'heroicon-o-printer', 'danger', self::url(), $deQue,
                );
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Un aviso por problema que Windows ve en la impresora (el mismo problema seguido es el mismo aviso, aunque pasen
     * horas): la referencia es desde cuándo. Se apaga solo cuando Windows deja de verlo (sigueValiendo).
     */
    private static function revisarWindows(): void
    {
        $problema = ColaImpresion::problemaDeWindows();

        if ($problema === null) {
            return;
        }

        $referencia = $problema['codigo'] . '-' . $problema['desde']->getTimestamp();

        if (! Cache::add('impresion.aviso.windows.' . $referencia, true, now()->addDay())) {
            return;
        }

        AvisosPanel::enFila('impresora-' . self::WINDOWS, function () use ($problema, $referencia): void {
            AvisosPanel::publicar(
                Permisos::quienesPueden(Permisos::IMPRESORA)->get(),
                $problema['titulo'], $problema['texto'], 'heroicon-o-printer', 'danger', self::url(),
                ['tipo' => self::WINDOWS, 'referencia' => $referencia],
            );
        });
    }

    /**
     * ¿La impresora se cayó de verdad? Con la oficina abierta, se conectó hoy y lleva más de MINUTOS_PARA_AVISAR sin
     * responder. Si dejó de responder en la última media hora antes de cerrar, no: la apagaron para irse. Lo mismo
     * pinta de rojo el ícono de arriba.
     */
    public static function caida(): bool
    {
        $ultima = ColaImpresion::ultimaConsulta();

        return $ultima !== null
            && $ultima->isToday()
            && $ultima->lt(now()->subMinutes(self::MINUTOS_PARA_AVISAR))
            && Horario::abierto(now())
            && Horario::abierto($ultima->copy()->addMinutes(self::MINUTOS_ANTES_DE_CERRAR));
    }

    /**
     * Uno o más tickets que no salieron ($tipo FALLIDO) o que vencieron (VENCIDO). Si alguien ya tenía un aviso de ese
     * tipo sin ver, ese cambia con todos juntos y la cuenta (sin volver a sonar); a los demás les llega uno nuevo. Nunca
     * frena lo que se estaba haciendo.
     *
     * @param  Collection<int, Impresion>  $impresiones
     */
    public static function tickets(string $tipo, Collection $impresiones): void
    {
        try {
            if (! in_array($tipo, [self::FALLIDO, self::VENCIDO], true) || $impresiones->isEmpty()) {
                return;
            }

            AvisosPanel::enFila('impresora-' . $tipo, function () use ($tipo, $impresiones): void {
                $anteriores = AvisosPanel::sinVerDe($tipo);
                $ids = $anteriores
                    ->flatMap(fn (DatabaseNotification $n): array => (array) (AvisosPanel::aviso($n)['impresiones'] ?? []))
                    ->merge($impresiones->map(fn (Impresion $i): int => (int) $i->getKey()))
                    ->map(fn ($id): int => (int) $id)
                    ->unique()
                    ->values();

                // Solo los que siguen así: uno que ya se volvió a imprimir no se cuenta
                $siguen = Impresion::query()
                    ->whereIn('id', $ids)
                    ->where('estado', $tipo === self::FALLIDO ? Impresion::FALLIDA : Impresion::VENCIDA)
                    ->orderBy('id')
                    ->get(['id', 'descripcion', 'error', 'sin_vencer']);

                if ($siguen->isEmpty()) {
                    return;
                }

                [$titulo, $cuerpo] = self::texto($tipo, $siguen);
                $color = $tipo === self::FALLIDO ? 'danger' : 'warning';
                $deQue = ['tipo' => $tipo, 'impresiones' => $siguen->pluck('id')->all()];

                // Sin ver y al frente: es un ticket que sigue sin salir (donde ya sonó, no vuelve a sonar)
                foreach ($anteriores as $aviso) {
                    AvisosPanel::actualizar($aviso, $titulo, $cuerpo, 'heroicon-o-printer', $color, self::url(), $deQue, deNuevo: true);
                }

                AvisosPanel::publicar(
                    Permisos::quienesPueden(Permisos::IMPRESORA)->whereNotIn('users.id', $anteriores->pluck('notifiable_id'))->get(),
                    $titulo, $cuerpo, 'heroicon-o-printer', $color, self::url(), $deQue,
                );
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * ¿Todavía hace falta este aviso? Lo pregunta AvisosPanel::apagarResueltos para los tipos de la impresora. Con
     * $notificacion, a uno de tickets del que ya se resolvieron algunos le reescribe el texto con los que siguen (sin
     * sonar ni cambiar si está visto): "No salieron 3 tickets" no queda así cuando falta uno solo.
     */
    public static function sigueValiendo(array $aviso, ?DatabaseNotification $notificacion = null): bool
    {
        $tipo = (string) ($aviso['tipo'] ?? '');

        if (! ColaImpresion::activa()) {
            return false;
        }

        if ($tipo === self::DESCONECTADA) {
            $referencia = (int) ($aviso['referencia'] ?? 0);
            $ultima = ColaImpresion::ultimaConsulta();

            // Sin la última consulta (se borró la caché) no se sabe: sigue mientras la oficina esté abierta, solo el día
            // del corte
            if ($ultima === null) {
                return $referencia > 0 && Horario::abierto(now())
                    && \Illuminate\Support\Carbon::createFromTimestamp($referencia, config('app.timezone'))->isToday();
            }

            // La misma regla con que se crea y con que el ícono se pone rojo: mientras siga ese mismo corte (de hoy)
            return self::caida() && $ultima->getTimestamp() === $referencia;
        }

        if ($tipo === self::WINDOWS) {
            $problema = ColaImpresion::problemaDeWindows();

            return $problema !== null && $problema['codigo'] . '-' . $problema['desde']->getTimestamp() === ($aviso['referencia'] ?? null);
        }

        $ids = array_map('intval', (array) ($aviso['impresiones'] ?? []));

        if ($ids === [] || ! in_array($tipo, [self::FALLIDO, self::VENCIDO], true)) {
            return false;
        }

        $siguen = Impresion::query()
            ->whereIn('id', $ids)
            ->where('estado', $tipo === self::FALLIDO ? Impresion::FALLIDA : Impresion::VENCIDA)
            ->orderBy('id')
            ->get(['id', 'descripcion', 'error', 'sin_vencer']);

        if ($siguen->isEmpty()) {
            return false;
        }

        if ($notificacion !== null && $siguen->count() < count(array_unique($ids))) {
            [$titulo, $cuerpo] = self::texto($tipo, $siguen);
            AvisosPanel::actualizar($notificacion, $titulo, $cuerpo, 'heroicon-o-printer', $tipo === self::FALLIDO ? 'danger' : 'warning', self::url(), [
                'tipo' => $tipo,
                'impresiones' => $siguen->pluck('id')->all(),
            ]);
        }

        return true;
    }

    /**
     * Para el ícono de arriba (al cargar la página y en cada pregunta de la campana):
     * - rojo: se cayó (la misma regla que el aviso, caida()) o hay tickets que no salieron sin resolver;
     * - verde: conectada (o un corte de menos de 2 minutos: todavía no hay nada que hacer);
     * - gris: apagada con la oficina cerrada, o todavía no se conectó hoy (antes de que alguien encienda la PC).
     * El texto dice lo mismo en palabras, para el lector de pantalla y al pasar el mouse.
     *
     * @return array{estado: string, color: string, texto: string}
     */
    public static function paraElIcono(): array
    {
        $estado = ColaImpresion::estado();
        $problemas = ColaImpresion::problemas();
        $caida = self::caida();
        $conectada = self::colorDeConexion($estado) === 'verde';
        $alerta = $conectada ? self::alertaDeLaPc() : null;

        $noSalieron = $problemas === 0 ? '' : ($problemas === 1 ? '1 ticket no salió' : "{$problemas} tickets no salieron");

        $texto = match (true) {
            $alerta !== null => $alerta . '.',
            $caida => 'desconectada. ' . $estado['detalle'],
            $conectada => 'conectada' . ($noSalieron !== '' ? ", pero {$noSalieron}" : '') . '.',
            default => Str::lower($estado['texto']) . '. ' . $estado['detalle'],
        };

        if (! $conectada && $noSalieron !== '') {
            $texto .= ' ' . Str::ucfirst($noSalieron) . '.';
        }

        return [
            'estado' => $estado['estado'],
            'color' => $problemas > 0 || $alerta !== null ? 'rojo' : self::colorDeConexion($estado),
            'texto' => 'Impresora de la oficina: ' . $texto,
        ];
    }

    /**
     * Lo que anda mal aunque la PC pregunte: está en el modo de prueba (guarda los tickets en un archivo, no imprime), o
     * dos PC atienden la impresora a la vez. En corto, para el ícono; la página lo explica con qué hacer.
     */
    public static function alertaDeLaPc(): ?string
    {
        $pc = ColaImpresion::laPc();
        $windows = ColaImpresion::problemaDeWindows();

        return match (true) {
            $pc['prueba'] => 'en modo de prueba, no imprime',
            $pc['otra'] !== null => 'dos PC atienden la impresora a la vez',
            // "La impresora no está sacando los tickets" → "la impresora no está sacando los tickets"
            $windows !== null => Str::lcfirst($windows['titulo']),
            default => null,
        };
    }

    /**
     * El color de la conexión sola, sin los tickets (el cuadro de arriba de la página): verde conectada, o con un corte
     * de menos de 2 minutos con la oficina abierta (todavía no hay nada que hacer); rojo si se cayó (caida()); gris
     * apagada con la oficina cerrada, o todavía no se conectó hoy.
     *
     * @param  array{estado: string, abierta: bool, segundos: int}|null  $estado  el de ColaImpresion::estado(), si ya se tiene
     */
    public static function colorDeConexion(?array $estado = null): string
    {
        $estado ??= ColaImpresion::estado();

        return match (true) {
            self::caida() => 'rojo',
            $estado['estado'] === 'conectada' => 'verde',
            // Un corte corto: todavía no hay nada que hacer. Uno largo que no es caída (la apagaron en la última media
            // hora antes de cerrar) va en gris, como de noche
            $estado['estado'] === 'desconectada' && $estado['abierta'] && $estado['segundos'] <= self::MINUTOS_PARA_AVISAR * 60 => 'verde',
            default => 'gris',
        };
    }

    /** La página "Impresora". */
    public static function url(): string
    {
        return route('filament.admin.pages.impresora', [], false);
    }

    /**
     * El título y el texto de un aviso de tickets, para el personal (de "tú").
     *
     * @param  Collection<int, Impresion>  $siguen  del más viejo al más nuevo
     * @return array{0: string, 1: string}
     */
    private static function texto(string $tipo, Collection $siguen): array
    {
        $ultimo = $siguen->last();
        $cuantos = $siguen->count();
        $que = (string) $ultimo->descripcion;
        // El error, en palabras (ColaImpresion::errorEnPalabras), con su punto final
        $error = filled($ultimo->error) ? ' ' . rtrim(Str::limit((string) $ultimo->error, 200), '.') . '.' : '';

        if ($tipo === self::FALLIDO) {
            return $cuantos === 1
                ? ['Un ticket no salió', "{$que}: Windows no lo aceptó " . ColaImpresion::INTENTOS . " veces.{$error} Si todavía hace falta, vuelve a imprimirlo en «Impresora»; si no, quítalo."]
                : ["No salieron {$cuantos} tickets", "El último: {$que}.{$error} Si todavía hacen falta, vuelve a imprimirlos en «Impresora»; si no, quítalos."];
        }

        $espera = $ultimo->sin_vencer ? ColaImpresion::DIAS_DE_ESPERA_TALONES . ' días' : ColaImpresion::HORAS_DE_ESPERA . ' horas';

        return $cuantos === 1
            ? ['Un ticket venció', "{$que} esperó más de {$espera} sin salir y ya no va a salir solo. Si todavía hace falta, vuelve a imprimirlo en «Impresora»; si no, quítalo."]
            : ["Vencieron {$cuantos} tickets", "Esperaron demasiado y ya no van a salir solos. El último: {$que}. Si todavía hacen falta, vuelve a imprimirlos en «Impresora»; si no, quítalos."];
    }
}
