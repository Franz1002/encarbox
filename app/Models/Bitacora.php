<?php

namespace App\Models;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * La bitácora (plan de seguridad del 17 de noviembre de 2026; la ve solo el superusuario, en
 * Seguridad → Bitácora): quién cambió qué. Lo que aprobó Franz ese día:
 *
 * - Cuentas: crear, editar, cambiar el rol, activar o desactivar, la contraseña y quitar bloqueos
 *   (App\Services\BitacoraCuentas).
 * - Paquetes que un administrador edita o borra (App\Services\BitacoraPaquetes).
 * - Cobros: confirmar pagos y quitar domicilios (App\Services\CobroDomicilio).
 * - Ajustes: la tarifa del domicilio, el QR de cobro, los mapas y el tipo de cambio (cada servicio).
 *
 * Cada anotación dice qué pasó en una frase y, debajo, lo que cambió ya en palabras ("Celular: 70000001 →
 * 70000002"). Nunca guarda una contraseña. Se guarda un año y no se cambia ni se borra a mano.
 */
class Bitacora extends Model
{
    public const UPDATED_AT = null;

    public const DIAS = 365;

    /** Área => [nombre, ícono]. */
    public const AREAS = [
        'cuentas' => ['Cuentas', 'heroicon-m-user'],
        'paquetes' => ['Paquetes', 'heroicon-m-cube'],
        'cobros' => ['Cobros', 'heroicon-m-banknotes'],
        'ajustes' => ['Ajustes', 'heroicon-m-cog-6-tooth'],
        // Desde el 18 de noviembre: cambiar el enlace privado de un vendedor (VendedorResource)
        'vendedores' => ['Vendedores', 'heroicon-m-building-storefront'],
        // Desde el 19 de noviembre: vaciar los datos de prueba antes de empezar a atender (`datos:vaciar-pruebas`)
        'sistema' => ['Sistema', 'heroicon-m-server-stack'],
    ];

    protected $table = 'bitacora';

    protected $fillable = ['user_id', 'area', 'descripcion', 'sujeto_type', 'sujeto_id', 'cambios', 'ip'];

    protected function casts(): array
    {
        return ['cambios' => 'array'];
    }

    protected static function booted(): void
    {
        // Es un registro: lo que pasó no se cambia ni se borra. Lo de más de un año se borra en bloque (olvidarViejos)
        static::updating(fn () => throw new AuthorizationException('La bitácora no se cambia.'));
        static::deleting(fn () => throw new AuthorizationException('La bitácora no se borra.'));
    }

    /** Quién lo hizo (null: desde el servidor). */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function sujeto(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Anota un cambio hecho por la persona de la sesión (o desde el servidor, si no hay sesión). $cambios
     * va ya en palabras: arma cada uno con cambio() o dato(). Nunca frena lo que se estaba haciendo: si algo
     * falla al anotar, queda en el registro del sistema y se sigue.
     */
    public static function anotar(string $area, string $descripcion, ?Model $sujeto = null, array $cambios = []): ?self
    {
        try {
            $anotada = self::create([
                'user_id' => auth()->id(),
                'area' => $area,
                'descripcion' => mb_substr($descripcion, 0, 255),
                'sujeto_type' => $sujeto?->getMorphClass(),
                'sujeto_id' => $sujeto?->getKey(),
                'cambios' => $cambios !== [] ? array_values($cambios) : null,
                // Desde un comando no hay conexión de nadie
                'ip' => app()->runningInConsole() && ! app()->runningUnitTests() ? null : request()->ip(),
            ]);

            // Lo de más de un año se borra de a poco, sin necesidad de una tarea programada
            if (random_int(1, 200) === 1) {
                self::olvidarViejos();
            }

            return $anotada;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Para lo que hay que leer y armar antes de anotar (BitacoraCuentas, BitacoraPaquetes): si algo falla al
     * armarlo, tampoco frena el cambio que se estaba guardando.
     */
    public static function sinFrenar(callable $anotar): void
    {
        try {
            $anotar();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Un cambio: "Celular: 70000001 → 70000002". */
    public static function cambio(string $campo, mixed $antes, mixed $despues): array
    {
        return ['campo' => $campo, 'antes' => self::valor($antes), 'despues' => self::valor($despues)];
    }

    /** Un dato suelto: "Rol: Caja". */
    public static function dato(string $campo, mixed $valor): array
    {
        return ['campo' => $campo, 'valor' => self::valor($valor)];
    }

    /** Un valor en palabras: vacío es "—", sí o no. */
    public static function valor(mixed $valor): string
    {
        return match (true) {
            $valor === null, $valor === '' => '—',
            is_bool($valor) => $valor ? 'Sí' : 'No',
            is_array($valor) => (string) json_encode($valor, JSON_UNESCAPED_UNICODE),
            default => mb_substr(trim((string) $valor), 0, 300),
        };
    }

    /** Lo que cambió, una línea por cosa, para mostrar. */
    public function lineas(): array
    {
        return collect($this->cambios ?? [])
            ->filter(fn ($c): bool => is_array($c) && isset($c['campo']))
            ->map(fn (array $c): string => array_key_exists('valor', $c)
                ? "{$c['campo']}: {$c['valor']}"
                : "{$c['campo']}: " . ($c['antes'] ?? '—') . ' → ' . ($c['despues'] ?? '—'))
            ->values()
            ->all();
    }

    /** Borra lo de más de un año. */
    public static function olvidarViejos(): int
    {
        return self::query()->where('created_at', '<', now()->subDays(self::DIAS))->delete();
    }
}
