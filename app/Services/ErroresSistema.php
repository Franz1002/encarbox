<?php

namespace App\Services;

use App\Filament\Resources\ErrorSistemaResource;
use App\Models\ErrorSistema;
use App\Models\User;
use App\Services\Avisos\AvisosPanel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Los errores del sistema, para el superusuario (3 de diciembre, a pedido de Franz: hasta ese día solo se veían
 * buscando en el registro por SSH). Cada error que Laravel reporta (bootstrap/app.php) se anota agrupado por tipo
 * (la clase y el lugar del código donde pasó): uno nuevo llega a la campana del superusuario y todos se ven en
 * Seguridad → Errores, con cuántas veces pasaron. «Ya está resuelto» lo da por cerrado; si vuelve a pasar, es uno nuevo.
 *
 * Lo que se guarda no lleva datos de clientes: el mensaje va sin números largos (celulares, carnets), correos ni la
 * consulta a la base (limpiar), y de dónde pasó, solo la ruta, sin lo de después del «?».
 *
 * Anotar nunca frena nada ni lanza otro error: si la base no responde (el error mismo puede ser ese), no se anota y
 * sigue el registro de siempre (storage/logs).
 */
final class ErroresSistema
{
    public const AVISO = 'error_sistema';

    /** Los resueltos se borran a los 90 días. */
    public const DIAS = 90;

    /** Cuántos avisos a la campana, como mucho, por hora: un fallo que trae muchos errores distintos no la llena. */
    public const AVISOS_POR_HORA = 10;

    private static bool $anotando = false;

    public static function anotar(Throwable $e): void
    {
        // Un error al anotar otro no se vuelve a anotar
        if (self::$anotando) {
            return;
        }

        self::$anotando = true;

        try {
            [$archivo, $linea] = self::lugar($e);
            $huella = hash('sha256', get_class($e) . '|' . $archivo . '|' . $linea);
            $ahora = now();

            $abierto = ErrorSistema::query()->where('huella', $huella)->whereNull('resuelto_at')->latest('id')->first();

            if ($abierto) {
                ErrorSistema::query()->whereKey($abierto->id)->update([
                    'veces' => \Illuminate\Support\Facades\DB::raw('veces + 1'),
                    'ultima_at' => $ahora,
                    'mensaje' => self::limpiar($e->getMessage()),
                    'donde' => self::donde(),
                    'updated_at' => $ahora,
                ]);

                return;
            }

            $error = ErrorSistema::create([
                'huella' => $huella,
                'clase' => Str::limit(get_class($e), 185, ''),
                'mensaje' => self::limpiar($e->getMessage()),
                'archivo' => $archivo !== null ? Str::limit($archivo, 250, '') : null,
                'linea' => $linea,
                'donde' => self::donde(),
                'veces' => 1,
                'primera_at' => $ahora,
                'ultima_at' => $ahora,
            ]);

            self::avisar($error);

            if (random_int(1, 100) === 1) {
                self::olvidarViejos();
            }
        } catch (Throwable) {
            // Sin base, sin tabla (antes de migrar) o cualquier otra cosa: queda el registro de siempre
        } finally {
            self::$anotando = false;
        }
    }

    /** El mensaje sin datos de clientes y corto. */
    public static function limpiar(string $mensaje): string
    {
        // Lo de una consulta a la base (QueryException): «(Connection: mysql, SQL: select … where telefono = 7001…)»
        $mensaje = (string) preg_replace('/\s*\(Connection:.*$/s', '', $mensaje);
        $mensaje = (string) preg_replace('/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', '[correo]', $mensaje);
        // Celulares, carnets, números de cuenta: 6 o más cifras seguidas (con espacios o guiones en medio)
        $mensaje = (string) preg_replace('/\+?\d[\d\s-]{4,}\d/u', '[número]', $mensaje);
        $mensaje = trim((string) preg_replace('/\s+/u', ' ', $mensaje));

        return Str::limit($mensaje !== '' ? $mensaje : '(sin mensaje)', 480);
    }

    /** ¿El aviso de la campana sigue valiendo? Mientras el error no se dé por resuelto. */
    public static function sigueValiendo(array $aviso): bool
    {
        return ErrorSistema::query()->whereKey((int) ($aviso['error'] ?? 0))->whereNull('resuelto_at')->exists();
    }

    /** «Ya está resuelto»: lo cierra. Si vuelve a pasar, se anota uno nuevo (y avisa otra vez). */
    public static function resolver(ErrorSistema $error, User $quien): void
    {
        ErrorSistema::query()->whereKey($error->id)->whereNull('resuelto_at')
            ->update(['resuelto_at' => now(), 'resuelto_por' => $quien->id, 'updated_at' => now()]);
    }

    public static function olvidarViejos(): int
    {
        return ErrorSistema::query()->whereNotNull('resuelto_at')->where('resuelto_at', '<', now()->subDays(self::DIAS))->delete();
    }

    /** Cuántos siguen abiertos (el número del menú). */
    public static function abiertos(): int
    {
        try {
            return ErrorSistema::query()->whereNull('resuelto_at')->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /** El lugar del código: el primero de la aplicación (app/…), si lo hay; si no, donde se lanzó. */
    private static function lugar(Throwable $e): array
    {
        $base = base_path() . DIRECTORY_SEPARATOR;
        $app = $base . 'app' . DIRECTORY_SEPARATOR;
        $candidatos = array_merge([['file' => $e->getFile(), 'line' => $e->getLine()]], $e->getTrace());

        foreach ($candidatos as $marco) {
            if (isset($marco['file']) && str_starts_with((string) $marco['file'], $app)) {
                return [str_replace('\\', '/', substr((string) $marco['file'], strlen($base))), (int) ($marco['line'] ?? 0)];
            }
        }

        $archivo = $e->getFile();

        return [$archivo !== '' ? str_replace('\\', '/', str_replace($base, '', $archivo)) : null, $e->getLine() ?: null];
    }

    private static function donde(): string
    {
        if (app()->runningInConsole()) {
            return 'Consola o cola';
        }

        $pedido = request();

        return Str::limit($pedido->method() . ' /' . ltrim($pedido->path(), '/'), 250, '');
    }

    private static function avisar(ErrorSistema $error): void
    {
        $clave = 'errores-sistema.avisos.' . now()->format('YmdH');
        Cache::add($clave, 0, now()->addHours(2));

        if (Cache::increment($clave) > self::AVISOS_POR_HORA) {
            return;
        }

        $superusuarios = User::query()->where('superusuario', true)->where('activo', true)->get();

        if ($superusuarios->isEmpty()) {
            return;
        }

        AvisosPanel::publicar(
            $superusuarios,
            'Error del sistema',
            $error->claseCorta() . ': ' . Str::limit($error->mensaje, 160) . ($error->donde ? ' · ' . $error->donde : ''),
            'heroicon-o-bug-ant',
            'danger',
            ErrorSistemaResource::getUrl('index'),
            ['tipo' => self::AVISO, 'error' => $error->id],
        );
    }
}
