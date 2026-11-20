<?php

namespace App\Services;

use App\Models\Impresion;
use App\Services\Avisos\AvisosImpresora;
use App\Support\Domicilio;
use App\Support\Horario;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Mike42\Escpos\PrintConnectors\FilePrintConnector;
use Mike42\Escpos\PrintConnectors\PrintConnector;
use Mike42\Escpos\PrintConnectors\WindowsPrintConnector;

/**
 * Impresión en la térmica cuando el sistema no corre en la PC que tiene la impresora.
 *
 * Con el sistema en el hosting, el servidor no llega a la impresora de la oficina. Entonces arma
 * el ticket igual que siempre, pero en vez de mandarlo a la impresora lo deja en espera (tabla
 * "impresiones"). En la PC de la oficina, `php artisan impresion:atender` pregunta cada pocos
 * segundos qué hay en espera, lo imprime y avisa cómo le fue.
 *
 * Se enciende con IMPRESION=cola en el .env del hosting. Sin eso, todo imprime directo como antes.
 *
 * Desde el 20 de noviembre, el panel muestra cómo está (la página "Impresora" y el ícono de arriba, a pedido de Franz):
 * si la PC de la oficina está conectada y desde cuándo, los cortes del día y los tickets que no salieron, con "Volver a
 * imprimir" y "Quitar". Y la campana avisa si se desconecta o si un ticket no sale (App\Services\Avisos\AvisosImpresora).
 */
class ColaImpresion
{
    /** Un ticket que esperó más que esto ya no sale solo: hay que pedirlo de nuevo con "Reimprimir". */
    public const HORAS_DE_ESPERA = 3;

    /**
     * Lo que lleva talones espera mucho más: los talones se pegan en los paquetes, y un paquete registrado
     * desde la calle con la oficina cerrada (de noche, un sábado) los necesita igual al abrir. El tope
     * está para que, después de un cierre largo, no salgan de golpe talones de paquetes que ya se fueron.
     */
    public const DIAS_DE_ESPERA_TALONES = 7;

    /** Intentos fallidos en la PC de la oficina antes de dar un ticket por perdido. */
    public const INTENTOS = 5;

    /** Cuántos tickets se entregan por consulta. */
    public const POR_CONSULTA = 3;

    /** Los tickets llevan datos de clientes: pasado este tiempo se borran de la tabla. */
    private const DIAS_QUE_SE_GUARDAN = 2;

    /** Si la PC de la oficina no preguntó en este tiempo, se la da por desconectada. */
    public const SEGUNDOS_SIN_NOTICIAS = 30;

    /** Cuántos cortes de un día se guardan, como mucho (los últimos). */
    private const MAX_CORTES = 50;

    private const ULTIMA_CONSULTA = 'impresion.ultima_consulta';

    /** Desde cuándo pregunta sin cortes. */
    private const CONECTADA_DESDE = 'impresion.conectada_desde';

    /** Los cortes de un día: impresion.cortes.2026-11-20 = [[desde, hasta], …] en segundos. */
    private const CORTES = 'impresion.cortes.';

    /** ¿Este sistema deja los tickets en espera en vez de imprimirlos él mismo? */
    public static function activa(): bool
    {
        return config('encarbox.impresion') === 'cola';
    }

    /**
     * Deja en espera un ticket ya armado (los bytes que irían a la impresora).
     * Con $sinVencer espera hasta que la oficina lo pida: es para lo que lleva talones.
     */
    public static function encolar(string $descripcion, string $bytes, bool $sinVencer = false): Impresion
    {
        // Lo que todavía espera con talones no se borra por antiguo: se borra después de salir o de vencer
        Impresion::where('created_at', '<', now()->subDays(self::DIAS_QUE_SE_GUARDAN))
            ->where(fn ($q) => $q->where('estado', '!=', Impresion::PENDIENTE)->orWhere('sin_vencer', false))
            ->delete();

        $impresion = Impresion::create([
            'descripcion' => Str::limit($descripcion, 150),
            'datos' => base64_encode($bytes),
            'estado' => Impresion::PENDIENTE,
            'sin_vencer' => $sinVencer,
            'user_id' => auth()->id(),
        ]);

        self::avisarSiLaOficinaNoEscucha($sinVencer);

        return $impresion;
    }

    /**
     * Lo que le toca imprimir a la PC de la oficina, lo más antiguo primero.
     * Lo que esperó demasiado se da por vencido: un ticket que sale horas después solo confunde.
     * Lo que lleva talones es la excepción y espera días.
     */
    public static function pendientes(): Collection
    {
        self::vencer();

        return Impresion::where('estado', Impresion::PENDIENTE)
            ->orderBy('id')
            ->limit(self::POR_CONSULTA)
            ->get();
    }

    /**
     * Da por vencido lo que esperó demasiado (3 horas; lo que lleva talones, 7 días) y lo avisa en la campana. Corre
     * cuando la PC de la oficina pregunta, al abrir la página "Impresora" y, una vez por minuto, cuando la campana
     * pregunta: así también vence con la PC desconectada. Devuelve los que vencieron ahora.
     */
    public static function vencer(): Collection
    {
        $candidatos = Impresion::query()
            ->where('estado', Impresion::PENDIENTE)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('sin_vencer', false)->where('created_at', '<', now()->subHours(self::HORAS_DE_ESPERA)))
                ->orWhere(fn ($q) => $q->where('sin_vencer', true)->where('created_at', '<', now()->subDays(self::DIAS_DE_ESPERA_TALONES))))
            ->get(['id', 'descripcion', 'sin_vencer', 'created_at']);

        // Uno por uno, y solo si sigue pendiente: si dos lo vencen a la vez, el aviso sale una sola vez
        $vencidas = $candidatos->filter(fn (Impresion $impresion): bool => Impresion::query()
            ->whereKey($impresion->getKey())
            ->where('estado', Impresion::PENDIENTE)
            ->update(['estado' => Impresion::VENCIDA]) === 1)->values();

        if ($vencidas->isNotEmpty()) {
            AvisosImpresora::tickets(AvisosImpresora::VENCIDO, $vencidas);
        }

        return $vencidas;
    }

    /** La PC de la oficina avisa si el ticket salió. Si falló, queda para otro intento. */
    public static function anotarResultado(Impresion $impresion, bool $impresa, ?string $error = null): void
    {
        // Un aviso repetido no cambia lo que ya quedó resuelto
        if ($impresion->estado !== Impresion::PENDIENTE) {
            return;
        }

        if ($impresa) {
            $impresion->update(['estado' => Impresion::IMPRESA, 'impresa_at' => now(), 'error' => null]);

            return;
        }

        $intentos = $impresion->intentos + 1;

        $impresion->update([
            'intentos' => $intentos,
            'error' => filled($error) ? Str::limit($error, 250) : null,
            'estado' => $intentos >= self::INTENTOS ? Impresion::FALLIDA : Impresion::PENDIENTE,
        ]);

        // Ya no sale solo: a la campana de los que imprimen, para que revisen la impresora y lo vuelvan a imprimir
        if ($impresion->estado === Impresion::FALLIDA) {
            AvisosImpresora::tickets(AvisosImpresora::FALLIDO, collect([$impresion]));
        }
    }

    /**
     * "Volver a imprimir" un ticket que no salió (falló o venció): vuelve a la fila como recién pedido (si no, uno
     * vencido vencería otra vez enseguida), a nombre de quien lo pide. Revisa y cambia en una sola consulta: si ya
     * no está así (otra persona lo volvió a imprimir o lo quitó), no hace nada y devuelve false.
     */
    public static function otraVez(int $id): bool
    {
        return Impresion::query()
            ->whereKey($id)
            ->whereIn('estado', [Impresion::FALLIDA, Impresion::VENCIDA])
            ->update([
                'estado' => Impresion::PENDIENTE,
                'intentos' => 0,
                'error' => null,
                'created_at' => now(),
                'user_id' => auth()->id(),
            ]) === 1;
    }

    /**
     * "Quitar" un ticket que ya no hace falta, en espera o que no salió: se borra (lleva datos de clientes, no hace
     * falta guardarlo). Si la PC de la oficina ya lo estaba imprimiendo, sale igual. False si ya no estaba.
     */
    public static function quitar(int $id): bool
    {
        return Impresion::query()
            ->whereKey($id)
            ->whereIn('estado', [Impresion::PENDIENTE, Impresion::FALLIDA, Impresion::VENCIDA])
            ->delete() === 1;
    }

    /**
     * Se anota cada vez que la PC de la oficina pregunta: así se sabe si está conectada. Si antes estuvo callada más de
     * SEGUNDOS_SIN_NOTICIAS (o es la primera vez), está conectada desde ahora; y si eso pasó el mismo día, fue un corte:
     * se anota para la página "Impresora". De un día para otro no es un corte: es la PC apagada de noche.
     */
    public static function anotarConsulta(): void
    {
        $ahora = now();
        $antes = self::ultimaConsulta();

        if ($antes === null || $antes->lt($ahora->copy()->subSeconds(self::SEGUNDOS_SIN_NOTICIAS))) {
            Cache::put(self::CONECTADA_DESDE, $ahora->getTimestamp(), $ahora->copy()->addDays(7));

            if ($antes !== null && $antes->isSameDay($ahora)) {
                $clave = self::CORTES . $ahora->toDateString();
                $cortes = (array) Cache::get($clave, []);
                $cortes[] = [$antes->getTimestamp(), $ahora->getTimestamp()];
                Cache::put($clave, array_slice($cortes, -self::MAX_CORTES), $ahora->copy()->addDays(2));
            }
        }

        // Se guarda una semana: así la página puede decir "la última vez fue ayer a las 19:02"
        Cache::put(self::ULTIMA_CONSULTA, $ahora->getTimestamp(), $ahora->copy()->addDays(7));
    }

    /** La última vez que la PC de la oficina preguntó (en la última semana), o null. */
    public static function ultimaConsulta(): ?Carbon
    {
        return self::momento(Cache::get(self::ULTIMA_CONSULTA));
    }

    /** Desde cuándo pregunta sin cortes, o null. Vale solo mientras está conectada. */
    public static function conectadaDesde(): ?Carbon
    {
        return self::momento(Cache::get(self::CONECTADA_DESDE));
    }

    /**
     * Los cortes de hoy, del más viejo al más nuevo, con el que sigue abierto al final (sin "hasta"): lo que estuvo sin
     * preguntar más de SEGUNDOS_SIN_NOTICIAS, mientras la PC estaba encendida ese día.
     *
     * @return list<array{desde: Carbon, hasta: ?Carbon, segundos: int, minutos: int}>
     */
    public static function cortesDeHoy(): array
    {
        $cortes = [];

        foreach ((array) Cache::get(self::CORTES . now()->toDateString(), []) as $corte) {
            $desde = self::momento($corte[0] ?? null);
            $hasta = self::momento($corte[1] ?? null);

            if ($desde !== null && $hasta !== null) {
                $cortes[] = self::corte($desde, $hasta);
            }
        }

        $ultima = self::ultimaConsulta();

        if ($ultima !== null && $ultima->isToday() && ! self::oficinaConectada()) {
            $cortes[] = self::corte($ultima, null);
        }

        return $cortes;
    }

    /**
     * Cómo está la impresora, para la página, el ícono de arriba y la campana:
     * - "conectada": la PC de la oficina preguntó en los últimos SEGUNDOS_SIN_NOTICIAS;
     * - "desconectada": preguntó en la última semana, pero ya no;
     * - "sin_noticias": no preguntó en la última semana.
     * "abierta": si la oficina está abierta ahora (con la oficina cerrada, que no esté conectada es lo normal).
     *
     * @return array{estado: string, abierta: bool, texto: string, detalle: string}
     */
    public static function estado(): array
    {
        $abierta = Horario::abierto(now());
        $ultima = self::ultimaConsulta();

        if (self::oficinaConectada()) {
            $desde = self::conectadaDesde() ?? $ultima;

            return [
                'estado' => 'conectada',
                'abierta' => $abierta,
                'texto' => 'Conectada',
                'detalle' => 'Desde ' . preg_replace('/^a /', '', self::cuando($desde)) . '.',
            ];
        }

        if ($ultima === null) {
            return [
                'estado' => 'sin_noticias',
                'abierta' => $abierta,
                'texto' => 'Desconectada',
                'detalle' => 'La PC de la oficina no se conectó en la última semana.',
            ];
        }

        return [
            'estado' => 'desconectada',
            'abierta' => $abierta,
            'texto' => 'Desconectada',
            'detalle' => ($ultima->isToday() ? 'Dejó de responder ' : 'La última vez que respondió fue ') . self::cuando($ultima) . '.',
        ];
    }

    /** "a las 08:02" hoy, "ayer a las 19:30", o "el 18 de noviembre a las 19:30". */
    public static function cuando(Carbon $momento): string
    {
        return match (true) {
            $momento->isToday() => 'a las ' . $momento->format('H:i'),
            $momento->isYesterday() => 'ayer a las ' . $momento->format('H:i'),
            default => 'el ' . Domicilio::fechaLegible($momento) . ' a las ' . $momento->format('H:i'),
        };
    }

    private static function momento(mixed $segundos): ?Carbon
    {
        return is_numeric($segundos) && (int) $segundos > 0
            ? Carbon::createFromTimestamp((int) $segundos, config('app.timezone'))
            : null;
    }

    /** @return array{desde: Carbon, hasta: ?Carbon, segundos: int, minutos: int} */
    private static function corte(Carbon $desde, ?Carbon $hasta): array
    {
        $segundos = (int) abs($desde->diffInSeconds($hasta ?? now()));

        return [
            'desde' => $desde,
            'hasta' => $hasta,
            'segundos' => $segundos,
            'minutos' => max(1, (int) ceil($segundos / 60)),
        ];
    }

    public static function oficinaConectada(): bool
    {
        $ultima = self::ultimaConsulta();

        return $ultima !== null && $ultima->gte(now()->subSeconds(self::SEGUNDOS_SIN_NOTICIAS));
    }

    /**
     * La impresora de ESTA PC. La usa el sistema cuando imprime directo y también
     * `impresion:atender` en la PC de la oficina.
     * Con IMPRESORA_TICKETS=archivo:C:/ruta/ticket.bin no imprime: guarda en ese archivo
     * lo que iría a la impresora. Sirve para probar sin gastar papel.
     */
    public static function conector(): PrintConnector
    {
        $impresora = (string) config('encarbox.impresora_tickets');

        return str_starts_with($impresora, 'archivo:')
            ? new FilePrintConnector(substr($impresora, 8))
            : new WindowsPrintConnector($impresora);
    }

    /** En el panel, quien pidió el ticket se entera si en la oficina no hay quien lo imprima. */
    private static function avisarSiLaOficinaNoEscucha(bool $sinVencer): void
    {
        if (app()->runningInConsole() || self::oficinaConectada()) {
            return;
        }

        Notification::make()
            ->title('La impresora de la oficina no está conectada')
            ->body($sinVencer
                ? 'Queda en espera y sale solo cuando abran "Impresora de Encarbox" en la PC de la oficina, aunque sea mañana.'
                : 'El ticket queda en espera. Sale solo cuando abran "Impresora de Encarbox" en la PC de la oficina. Si pasan más de ' . self::HORAS_DE_ESPERA . ' horas, pídelo otra vez con "Reimprimir".')
            ->warning()
            ->persistent()
            ->send();
    }
}
