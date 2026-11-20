<?php

namespace App\Services;

use App\Models\Acceso;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * El bloqueo de una cuenta por contraseñas equivocadas (plan de seguridad del 17 de noviembre de 2026):
 * 5 intentos fallidos la bloquean 5 minutos, aunque después se escriba la contraseña correcta.
 * Solo el superusuario puede quitar el bloqueo antes (en Usuarios), y la persona tiene que avisarle.
 *
 * Se cuenta por correo, exista o no la cuenta: así el mensaje de bloqueo no le dice a nadie qué
 * correos tienen cuenta. Se guarda en la caché (en el hosting, la base de datos). Aparte, el panel ya
 * deja solo 5 intentos por minuto desde una misma conexión.
 */
final class BloqueoCuentas
{
    public const INTENTOS = 5;

    public const MINUTOS = 5;

    /** Los fallos se olvidan pasado este tiempo desde el primero: cinco errores en un mes no bloquean nada. */
    public const VENTANA_MINUTOS = 15;

    /** Hasta cuándo está bloqueada la cuenta de ese correo, o null si no lo está. */
    public static function hasta(?string $correo): ?Carbon
    {
        $hasta = Cache::get(self::clave('bloqueo', $correo));

        if (! is_numeric($hasta)) {
            return null;
        }

        $hasta = Carbon::createFromTimestamp((int) $hasta, config('app.timezone'));

        return $hasta->isFuture() ? $hasta : null;
    }

    /**
     * Anota un intento fallido. Si con este se llega al límite, bloquea la cuenta y devuelve hasta
     * cuándo; si no, null.
     */
    public static function fallo(?string $correo): ?Carbon
    {
        $clave = self::clave('fallos', $correo);

        Cache::add($clave, 0, now()->addMinutes(self::VENTANA_MINUTOS));
        $fallos = (int) Cache::increment($clave);

        if ($fallos < self::INTENTOS) {
            return null;
        }

        $hasta = now()->addMinutes(self::MINUTOS);
        Cache::put(self::clave('bloqueo', $correo), $hasta->getTimestamp(), $hasta);
        Cache::forget($clave);

        logger()->warning('Inicio de sesión: cuenta bloqueada por intentos fallidos', [
            'correo' => self::normal($correo),
            'hasta' => $hasta->format('H:i'),
            'ip' => request()->ip(),
        ]);
        Acceso::anotar('bloqueo', null, self::normal($correo), 'Hasta las ' . $hasta->format('H:i') . ', por ' . self::INTENTOS . ' contraseñas equivocadas');

        return $hasta;
    }

    /** Cuántos intentos le quedan antes del bloqueo. */
    public static function quedan(?string $correo): int
    {
        return max(0, self::INTENTOS - (int) Cache::get(self::clave('fallos', $correo), 0));
    }

    /** Entró bien: los fallos de antes ya no cuentan. */
    public static function entro(?string $correo): void
    {
        Cache::forget(self::clave('fallos', $correo));
    }

    /** El superusuario quita el bloqueo antes de tiempo (Usuarios → "Quitar bloqueo"). */
    public static function quitar(?string $correo): void
    {
        Cache::forget(self::clave('bloqueo', $correo));
        Cache::forget(self::clave('fallos', $correo));

        logger()->info('Inicio de sesión: el superusuario quitó un bloqueo', [
            'correo' => self::normal($correo),
            'usuario' => auth()->id(),
        ]);
        Acceso::anotar('desbloqueo', null, self::normal($correo), 'Lo quitó ' . (auth()->user()?->name ?? 'alguien desde el servidor'));
        BitacoraCuentas::bloqueoQuitado(self::normal($correo));
    }

    /** "Bloqueada hasta las 19:52", para mostrar en Usuarios; null si no está bloqueada. */
    public static function texto(?string $correo): ?string
    {
        $hasta = self::hasta($correo);

        return $hasta ? 'Bloqueada hasta las ' . $hasta->format('H:i') . ' por contraseñas equivocadas' : null;
    }

    private static function normal(?string $correo): string
    {
        return mb_strtolower(trim((string) $correo));
    }

    private static function clave(string $que, ?string $correo): string
    {
        // El correo va resumido: la clave no lleva datos de nadie
        return 'inicio-sesion-' . $que . ':' . sha1(self::normal($correo));
    }
}
