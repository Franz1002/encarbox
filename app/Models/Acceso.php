<?php

namespace App\Models;

use App\Support\Navegador;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * El registro de accesos (plan de seguridad del 17 de noviembre de 2026; lo ve solo el superusuario, en
 * Seguridad → Accesos): cada inicio de sesión, bien o mal, los bloqueos y desbloqueos y las sesiones
 * cerradas por no usarlas, con la conexión (IP) y el equipo. Desde el 18 de noviembre, también cada consulta
 * del seguimiento del paquete en la web, acierte o no (SeguimientoController), y cada vez que se abre el enlace
 * privado de un vendedor, o uno que no existe (VendedorController).
 *
 * Lo sospechoso queda marcado: una cuenta bloqueada, 5 o más intentos fallidos seguidos desde una misma
 * conexión en una hora, y una entrada después de varios intentos fallidos con esa cuenta o desde una
 * conexión que ya es sospechosa. "Seguidos" quiere decir sin una entrada correcta en el medio: en la
 * oficina todos salen a internet por la misma conexión, y así los errores de unos y otros, con entradas
 * correctas entre medio, no se suman ni hacen sospechosa la entrada de un compañero. Con el seguimiento de la web
 * es igual, contado aparte: 5 o más consultas fallidas seguidas desde una conexión, el freno por demasiadas, y
 * un acierto después de esas 5 (alguien que prueba números hasta encontrar un paquete). Con los enlaces de los
 * vendedores, lo mismo, contado aparte: 5 o más enlaces que no existen, seguidos, desde una conexión.
 *
 * Se guarda un año (lo aprobó Franz el 17 de noviembre) y no se cambia ni se borra a mano.
 */
class Acceso extends Model
{
    public const UPDATED_AT = null;

    public const DIAS = 365;

    /** Desde cuántos intentos fallidos seguidos desde una misma conexión, en una hora, se marca como sospechoso. */
    public const FALLOS_SOSPECHOSOS = 5;

    /** Con cuántos intentos fallidos de esa cuenta (en la última hora, desde su última entrada) una entrada se marca como sospechosa. */
    public const FALLOS_ANTES_DE_ENTRAR = 3;

    /** Tipo => [lo que se lee en la pantalla, color]. */
    public const TIPOS = [
        'ingreso' => ['Entró', 'success'],
        'fallido' => ['Contraseña equivocada', 'danger'],
        'bloqueo' => ['Cuenta bloqueada', 'danger'],
        'bloqueada' => ['Intentó con la cuenta bloqueada', 'warning'],
        'demasiados' => ['Demasiados intentos desde esa conexión', 'warning'],
        'desbloqueo' => ['Bloqueo quitado', 'gray'],
        'inactiva' => ['Sesión cerrada por no usarla', 'gray'],
        // El seguimiento del paquete en la web (SeguimientoController)
        'seguimiento' => ['Consultó un paquete en la web', 'success'],
        'seguimiento_fallido' => ['Seguimiento: datos equivocados', 'danger'],
        'seguimiento_frenado' => ['Seguimiento frenado: muchos intentos', 'warning'],
        // El enlace privado de un vendedor (VendedorController)
        'vendedor' => ['Abrió el enlace de un vendedor', 'success'],
        'vendedor_fallido' => ['Enlace de vendedor que no existe', 'danger'],
        // La consulta de la tienda en línea (TiendaApiController) con una clave que no es la del sistema
        'tienda_clave' => ['Consulta de la tienda con otra clave', 'danger'],
    ];

    /** Los que cuentan como intento fallido de una conexión. */
    private const FALLOS = ['fallido', 'bloqueada', 'demasiados'];

    /** Lo mismo en el seguimiento de la web, que se cuenta aparte del inicio de sesión. */
    private const FALLOS_SEGUIMIENTO = ['seguimiento_fallido', 'seguimiento_frenado'];

    /** Y en los enlaces de los vendedores, aparte de los dos. */
    private const FALLOS_VENDEDOR = ['vendedor_fallido'];

    protected $table = 'accesos';

    protected $fillable = ['tipo', 'user_id', 'correo', 'ip', 'equipo', 'detalle', 'sospechoso'];

    protected function casts(): array
    {
        return ['sospechoso' => 'boolean'];
    }

    protected static function booted(): void
    {
        // Es un registro: lo que pasó no se cambia ni se borra. Lo de más de un año se borra en bloque (olvidarViejos)
        static::updating(fn () => throw new AuthorizationException('El registro de accesos no se cambia.'));
        static::deleting(fn () => throw new AuthorizationException('El registro de accesos no se borra.'));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Anota un acceso con la conexión y el equipo del pedido de ahora. $correo es lo que se escribió para
     * entrar; si es de una cuenta y no se pasó $usuario, se busca. Nunca frena lo que se estaba haciendo:
     * si algo falla al anotar, queda en el registro del sistema y se sigue.
     */
    public static function anotar(string $tipo, ?User $usuario = null, ?string $correo = null, ?string $detalle = null): ?self
    {
        try {
            $correo = $correo !== null ? mb_substr(mb_strtolower(trim($correo)), 0, 191) : null;
            $usuario ??= self::cuentaDe($correo);
            $ip = request()->ip();
            // Lo de la web se cuenta aparte, cada cosa con lo suyo: sus aciertos y fallos no se mezclan con los del
            // inicio de sesión
            [$fallos, $acierto] = match (true) {
                in_array($tipo, ['seguimiento', ...self::FALLOS_SEGUIMIENTO], true) => [self::FALLOS_SEGUIMIENTO, 'seguimiento'],
                in_array($tipo, ['vendedor', ...self::FALLOS_VENDEDOR], true) => [self::FALLOS_VENDEDOR, 'vendedor'],
                default => [self::FALLOS, 'ingreso'],
            };
            $deLaConexion = in_array($tipo, [...$fallos, $acierto], true) ? self::fallosRecientes($ip, $fallos, $acierto) : 0;
            $deLaCuenta = $tipo === 'ingreso' ? self::fallosDeLaCuenta($usuario) : 0;

            $sospechoso = match ($tipo) {
                'bloqueo', 'seguimiento_frenado', 'tienda_clave' => true,
                'fallido', 'bloqueada', 'demasiados', 'seguimiento_fallido', 'vendedor_fallido' => $deLaConexion + 1 >= self::FALLOS_SOSPECHOSOS,
                'ingreso' => $deLaCuenta >= self::FALLOS_ANTES_DE_ENTRAR || $deLaConexion >= self::FALLOS_SOSPECHOSOS,
                'seguimiento', 'vendedor' => $deLaConexion >= self::FALLOS_SOSPECHOSOS,
                default => false,
            };

            // Lo sospechoso dice por qué, para que se entienda sin hacer cuentas
            if ($tipo === 'ingreso' && $sospechoso) {
                $detalle = $deLaCuenta >= self::FALLOS_ANTES_DE_ENTRAR
                    ? "Entró después de {$deLaCuenta} intentos fallidos con esta cuenta en la última hora."
                    : "Entró desde una conexión con {$deLaConexion} intentos fallidos seguidos en la última hora.";
            } elseif (in_array($tipo, self::FALLOS, true) && $sospechoso) {
                $motivo = 'Van ' . ($deLaConexion + 1) . ' intentos fallidos seguidos desde esta conexión en la última hora.';
                $detalle = $detalle !== null ? rtrim($detalle, '.') . '. ' . $motivo : $motivo;
            } elseif ($tipo === 'seguimiento_fallido' && $sospechoso) {
                $motivo = 'Van ' . ($deLaConexion + 1) . ' consultas fallidas seguidas desde esta conexión en la última hora.';
                $detalle = $detalle !== null ? rtrim($detalle, '.') . '. ' . $motivo : $motivo;
            } elseif ($tipo === 'seguimiento' && $sospechoso) {
                $motivo = "Acertó después de {$deLaConexion} consultas fallidas seguidas desde esta conexión en la última hora.";
                $detalle = $detalle !== null ? rtrim($detalle, '.') . '. ' . $motivo : $motivo;
            } elseif ($tipo === 'vendedor_fallido' && $sospechoso) {
                $motivo = 'Van ' . ($deLaConexion + 1) . ' enlaces que no existen, seguidos, desde esta conexión en la última hora.';
                $detalle = $detalle !== null ? rtrim($detalle, '.') . '. ' . $motivo : $motivo;
            } elseif ($tipo === 'vendedor' && $sospechoso) {
                $motivo = "Llegó después de {$deLaConexion} enlaces que no existen, seguidos, desde esta conexión en la última hora.";
                $detalle = $detalle !== null ? rtrim($detalle, '.') . '. ' . $motivo : $motivo;
            }

            $acceso = self::create([
                'tipo' => $tipo,
                'user_id' => $usuario?->getKey(),
                'correo' => $correo ?? $usuario?->email,
                'ip' => $ip,
                'equipo' => mb_substr(Navegador::resumen(request()->userAgent()), 0, 120),
                'detalle' => $detalle !== null ? mb_substr($detalle, 0, 255) : null,
                'sospechoso' => $sospechoso,
            ]);

            // Lo de más de un año se borra de a poco, sin necesidad de una tarea programada
            if (random_int(1, 200) === 1) {
                self::olvidarViejos();
            }

            return $acceso;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Intentos fallidos seguidos desde esta conexión: en la última hora y después del último acierto desde ella.
     * Sin más datos, los del inicio de sesión; el seguimiento de la web pasa los suyos.
     */
    public static function fallosRecientes(?string $ip, array $fallos = self::FALLOS, string $acierto = 'ingreso'): int
    {
        if ($ip === null || $ip === '') {
            return 0;
        }

        $ultimaEntrada = self::query()->where('ip', $ip)->where('tipo', $acierto)->max('id');

        return self::query()
            ->where('ip', $ip)
            ->whereIn('tipo', $fallos)
            ->where('created_at', '>=', now()->subHour())
            ->when($ultimaEntrada !== null, fn ($q) => $q->where('id', '>', $ultimaEntrada))
            ->count();
    }

    /** Intentos fallidos con esta cuenta en la última hora, sin contar los de antes de su última entrada. */
    public static function fallosDeLaCuenta(?User $usuario): int
    {
        if ($usuario === null) {
            return 0;
        }

        $ultimaEntrada = self::query()->where('user_id', $usuario->getKey())->where('tipo', 'ingreso')->max('id');

        return self::query()
            ->where('user_id', $usuario->getKey())
            ->whereIn('tipo', self::FALLOS)
            ->where('created_at', '>=', now()->subHour())
            ->when($ultimaEntrada !== null, fn ($q) => $q->where('id', '>', $ultimaEntrada))
            ->count();
    }

    /** Borra lo de más de un año. */
    public static function olvidarViejos(): int
    {
        return self::query()->where('created_at', '<', now()->subDays(self::DIAS))->delete();
    }

    /** La cuenta de ese correo, sin importar mayúsculas. */
    private static function cuentaDe(?string $correo): ?User
    {
        return $correo ? User::query()->whereRaw('LOWER(email) = ?', [$correo])->first() : null;
    }
}
