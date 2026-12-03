<?php

namespace App\Services;

use App\Models\Acceso;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

/**
 * La sesión se cierra a las 2 horas sin uso, salvo la de quien está en ruta (plan de seguridad del
 * 17 de noviembre de 2026: "solo se cortaría en caso que no estén trabajando").
 *
 * "Uso" es lo que hace la persona: tocar, escribir, abrir una página. Lo que llega solo (el mapa que se
 * actualiza cada 20 segundos, las conversaciones, la ubicación en vivo) no cuenta. Por eso no alcanza
 * con la duración de la sesión de Laravel: esos pedidos la mantienen viva.
 *
 * - La página lo vigila (public/js/sesion-inactiva.js): anota cada uso, se lo cuenta al servidor como
 *   mucho una vez por minuto (SesionController::uso) y, a las 2 horas sin uso, le pide cerrar la
 *   sesión (SesionController::inactiva). Si la persona está en ruta, el servidor dice que siga.
 * - Si la página no lo hace (una pestaña dormida, el JavaScript apagado), el servidor la cierra igual a
 *   las 2 horas y 2 minutos, en el siguiente pedido (App\Http\Middleware\CerrarSesionInactiva).
 */
final class SesionInactiva
{
    public const MINUTOS = 120;

    /** El servidor espera un poco más: lo normal es que cierre la página, con su aviso. */
    public const MINUTOS_SERVIDOR = 122;

    private const CLAVE = 'encarbox.ultimo_uso';

    /** La persona usó el sistema ahora. */
    public static function marcar(): void
    {
        session()->put(self::CLAVE, now()->getTimestamp());
    }

    /** Minutos desde el último uso, o null si esta sesión todavía no tiene ninguno anotado. */
    public static function minutosSinUso(): ?float
    {
        $ultimo = session(self::CLAVE);

        return is_numeric($ultimo) ? (now()->getTimestamp() - (int) $ultimo) / 60 : null;
    }

    /** Cierra la sesión: la cuenta sale, la sesión vieja deja de servir y "Recordarme" (de antes) también. */
    public static function cerrar(Request $request): void
    {
        logger()->info('Sesión cerrada por inactividad', ['usuario' => Filament::auth()->id()]);

        $usuario = Filament::auth()->user();
        Acceso::anotar('inactiva', $usuario instanceof User ? $usuario : null);

        Filament::auth()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /** El inicio de sesión, con el aviso de por qué se cerró (IniciarSesion::mount). */
    public static function urlInicio(): string
    {
        return route('filament.admin.auth.login', ['inactiva' => 1]);
    }
}
