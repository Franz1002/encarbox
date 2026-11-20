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
 *   después de haberse conectado ese día. Uno por corte. Se apaga solo cuando vuelve a preguntar o al cerrar la oficina.
 * - "Un ticket no salió": la impresora falló 5 veces con él (ColaImpresion::INTENTOS).
 * - "Un ticket venció": esperó más de 3 horas (los talones, 7 días) y ya no va a salir solo.
 * Los de tickets van agrupados, como los mensajes de una conversación: "No salieron 3 tickets". Se apagan cuando ninguno
 * sigue así (se volvió a imprimir o se quitó, en la página "Impresora"). No van al celular.
 */
final class AvisosImpresora
{
    public const DESCONECTADA = 'impresora';

    public const FALLIDO = 'ticket_fallido';

    public const VENCIDO = 'ticket_vencido';

    public const TIPOS = [self::DESCONECTADA, self::FALLIDO, self::VENCIDO];

    /** Minutos sin noticias de la PC de la oficina, con la oficina abierta, para avisar que se desconectó. */
    public const MINUTOS_PARA_AVISAR = 2;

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
            }

            $ultima = ColaImpresion::ultimaConsulta();

            // Solo si se conectó hoy (antes de que alguien la encienda, que no esté es lo normal), con la oficina abierta
            if ($ultima === null || ! $ultima->isToday() || ! Horario::abierto(now())
                || $ultima->gt(now()->subMinutes(self::MINUTOS_PARA_AVISAR))) {
                return;
            }

            // Un aviso por corte: la referencia es la última vez que preguntó. Dos páginas a la vez no lo repiten
            $referencia = (string) $ultima->getTimestamp();

            if (! Cache::add('impresion.aviso.' . $referencia, true, now()->addDay())) {
                return;
            }

            AvisosPanel::publicar(
                Permisos::quienesPueden(Permisos::IMPRESORA)->get(),
                'La impresora se desconectó',
                'La PC de la oficina dejó de responder ' . ColaImpresion::cuando($ultima)
                    . '. Revisa que la ventana «Impresora de Encarbox» siga abierta y que haya internet.',
                'heroicon-o-printer',
                'danger',
                self::url(),
                ['tipo' => self::DESCONECTADA, 'referencia' => $referencia],
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Uno o más tickets que no salieron ($tipo FALLIDO) o que vencieron (VENCIDO). Si ya había un aviso de ese tipo sin
     * ver, lo reemplaza con todos juntos y la cuenta. Nunca frena lo que se estaba haciendo.
     *
     * @param  Collection<int, Impresion>  $impresiones
     */
    public static function tickets(string $tipo, Collection $impresiones): void
    {
        try {
            $usuarios = Permisos::quienesPueden(Permisos::IMPRESORA)->get();

            if (! in_array($tipo, [self::FALLIDO, self::VENCIDO], true) || $usuarios->isEmpty() || $impresiones->isEmpty()) {
                return;
            }

            AvisosPanel::enFila('impresora-' . $tipo, function () use ($tipo, $impresiones, $usuarios): void {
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

                AvisosPanel::borrar($anteriores);

                if ($siguen->isEmpty()) {
                    return;
                }

                [$titulo, $cuerpo] = self::texto($tipo, $siguen);

                AvisosPanel::publicar($usuarios, $titulo, $cuerpo, 'heroicon-o-printer', $tipo === self::FALLIDO ? 'danger' : 'warning', self::url(), [
                    'tipo' => $tipo,
                    'impresiones' => $siguen->pluck('id')->all(),
                ]);
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** ¿Todavía hace falta este aviso? Lo pregunta AvisosPanel::apagarResueltos para los tipos de la impresora. */
    public static function sigueValiendo(array $aviso): bool
    {
        $tipo = (string) ($aviso['tipo'] ?? '');

        if (! ColaImpresion::activa()) {
            return false;
        }

        if ($tipo === self::DESCONECTADA) {
            $ultima = ColaImpresion::ultimaConsulta();

            // Mientras siga el mismo corte (no volvió a preguntar) y la oficina esté abierta
            return $ultima !== null
                && (string) $ultima->getTimestamp() === (string) ($aviso['referencia'] ?? '')
                && ! ColaImpresion::oficinaConectada()
                && Horario::abierto(now());
        }

        $ids = array_map('intval', (array) ($aviso['impresiones'] ?? []));

        return $ids !== [] && in_array($tipo, [self::FALLIDO, self::VENCIDO], true)
            && Impresion::query()
                ->whereIn('id', $ids)
                ->where('estado', $tipo === self::FALLIDO ? Impresion::FALLIDA : Impresion::VENCIDA)
                ->exists();
    }

    /**
     * Para el ícono de arriba (al cargar la página y en cada pregunta de la campana): verde conectada, rojo desconectada
     * con la oficina abierta, gris desconectada con la oficina cerrada (es lo normal de noche).
     *
     * @return array{estado: string, color: string, texto: string}
     */
    public static function paraElIcono(): array
    {
        $estado = ColaImpresion::estado();

        return [
            'estado' => $estado['estado'],
            'color' => match (true) {
                $estado['estado'] === 'conectada' => 'verde',
                $estado['abierta'] => 'rojo',
                default => 'gris',
            },
            'texto' => 'Impresora de la oficina: ' . Str::lower($estado['texto']) . '. ' . $estado['detalle'],
        ];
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
        $error = filled($ultimo->error) ? ' (' . Str::limit((string) $ultimo->error, 80) . ')' : '';

        if ($tipo === self::FALLIDO) {
            return $cuantos === 1
                ? ['Un ticket no salió', "{$que}: la impresora falló " . ColaImpresion::INTENTOS . " veces{$error}. Revisa la impresora y vuelve a imprimirlo en «Impresora»."]
                : ["No salieron {$cuantos} tickets", "El último: {$que}{$error}. Revisa la impresora y vuelve a imprimirlos en «Impresora»."];
        }

        $espera = $ultimo->sin_vencer ? ColaImpresion::DIAS_DE_ESPERA_TALONES . ' días' : ColaImpresion::HORAS_DE_ESPERA . ' horas';

        return $cuantos === 1
            ? ['Un ticket venció', "{$que} esperó más de {$espera} sin salir y ya no va a salir solo. Si todavía hace falta, vuelve a imprimirlo en «Impresora»."]
            : ["Vencieron {$cuantos} tickets", "Esperaron demasiado y ya no van a salir solos. El último: {$que}. Si todavía hacen falta, vuelve a imprimirlos en «Impresora»."];
    }
}
