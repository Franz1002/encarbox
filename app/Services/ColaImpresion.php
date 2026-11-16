<?php

namespace App\Services;

use App\Models\Impresion;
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
    private const SEGUNDOS_SIN_NOTICIAS = 30;

    private const ULTIMA_CONSULTA = 'impresion.ultima_consulta';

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
        Impresion::where('estado', Impresion::PENDIENTE)
            ->where('sin_vencer', false)
            ->where('created_at', '<', now()->subHours(self::HORAS_DE_ESPERA))
            ->update(['estado' => Impresion::VENCIDA]);

        Impresion::where('estado', Impresion::PENDIENTE)
            ->where('sin_vencer', true)
            ->where('created_at', '<', now()->subDays(self::DIAS_DE_ESPERA_TALONES))
            ->update(['estado' => Impresion::VENCIDA]);

        return Impresion::where('estado', Impresion::PENDIENTE)
            ->orderBy('id')
            ->limit(self::POR_CONSULTA)
            ->get();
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
    }

    /** Se anota cada vez que la PC de la oficina pregunta: así se sabe si está conectada. */
    public static function anotarConsulta(): void
    {
        Cache::put(self::ULTIMA_CONSULTA, now()->getTimestamp(), now()->addDay());
    }

    /** La última vez que la PC de la oficina preguntó (en el último día), o null. */
    public static function ultimaConsulta(): ?Carbon
    {
        $momento = Cache::get(self::ULTIMA_CONSULTA);

        return $momento ? Carbon::createFromTimestamp((int) $momento, config('app.timezone')) : null;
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
