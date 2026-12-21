<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\User;
use App\Support\Permisos;
use App\Support\Telefono;

/**
 * Lo de las cuentas en la bitácora (App\Models\Bitacora): crear, editar, el rol, activar o desactivar, la
 * contraseña (sin guardarla nunca) y quitar un bloqueo.
 *
 * Los cambios de la cuenta los anota el modelo (User::booted, al guardar), vengan de Usuarios, de Mi cuenta o
 * de un comando en el servidor. El rol no es una columna de la cuenta (lo guarda Spatie aparte): lo anotan las
 * páginas de Usuarios, que saben cuál tenía antes.
 */
final class BitacoraCuentas
{
    /** Lo que se anota de una cuenta. Lo demás (el "Recordarme", las casillas del registro) no es un cambio de sus datos. */
    private const CAMPOS = [
        'name' => 'Nombre',
        'email' => 'Correo',
        'celular' => 'Celular',
        'activo' => 'Cuenta',
        // Desde el 21 de diciembre (V4): «Sucursal: Todas → Quillacollo»
        'sucursal_id' => 'Sucursal',
        'password' => 'Contraseña',
        'superusuario' => 'Superusuario',
    ];

    /** Mientras el inicio de sesión revisa la contraseña (alEntrar). */
    private static bool $entrando = false;

    /**
     * Al entrar, Laravel vuelve a cifrar la contraseña si cambió la forma de cifrarla (más vueltas, otro
     * método): es la misma contraseña, no un cambio. Lo que se guarda mientras se entra no se anota como
     * "Cambió la contraseña" (IniciarSesion::authenticate).
     */
    public static function alEntrar(callable $entrar): mixed
    {
        self::$entrando = true;

        try {
            return $entrar();
        } finally {
            self::$entrando = false;
        }
    }

    public static function creada(User $usuario): void
    {
        Bitacora::anotar('cuentas', 'Creó la cuenta de ' . $usuario->name, $usuario, [
            Bitacora::dato('Correo', $usuario->email),
            Bitacora::dato('Celular', Telefono::corto($usuario->celular)),
            Bitacora::dato('Rol', self::rolDe($usuario)),
            Bitacora::dato('Sucursal', Sucursales::nombreDe($usuario->sucursal_id)),
            Bitacora::dato('Cuenta', self::estado($usuario->activo)),
        ]);
    }

    /** Se acaba de guardar la cuenta: anota lo que cambió (User::booted). */
    public static function cambiada(User $usuario): void
    {
        Bitacora::sinFrenar(fn () => self::anotarCambios($usuario));
    }

    private static function anotarCambios(User $usuario): void
    {
        // Solo lo de la lista, en el orden del formulario (no en el que se guardó)
        $cambios = array_intersect_key(array_replace(self::CAMPOS, $usuario->getChanges()), $usuario->getChanges(), self::CAMPOS);

        if ($cambios === [] || (self::$entrando && array_keys($cambios) === ['password'])) {
            return;
        }

        $antes = $usuario->getPrevious();
        $quien = auth()->user();
        $propia = $quien instanceof User && $quien->is($usuario);
        $lineas = [];

        foreach ($cambios as $campo => $nuevo) {
            $viejo = $antes[$campo] ?? null;

            $lineas[] = match ($campo) {
                // La contraseña nunca se guarda, ni cifrada: solo que se cambió
                'password' => Bitacora::dato('Contraseña', 'cambiada'),
                'activo' => Bitacora::cambio('Cuenta', self::estado($viejo), self::estado($nuevo)),
                'superusuario' => Bitacora::cambio('Superusuario', (bool) $viejo, (bool) $nuevo),
                'celular' => Bitacora::cambio('Celular', Telefono::corto($viejo), Telefono::corto($nuevo)),
                'sucursal_id' => Bitacora::cambio('Sucursal', Sucursales::nombreDe($viejo !== null ? (int) $viejo : null), Sucursales::nombreDe($nuevo !== null ? (int) $nuevo : null)),
                default => Bitacora::cambio(self::CAMPOS[$campo], $viejo, $nuevo),
            };
        }

        $nombre = $usuario->name;
        $solo = array_keys($cambios);

        $descripcion = match (true) {
            array_key_exists('superusuario', $cambios) => $usuario->superusuario
                ? "Marcó a {$nombre} como superusuario"
                : "Le quitó a {$nombre} la marca de superusuario",
            $solo === ['activo'] => ($usuario->activo ? 'Activó' : 'Desactivó') . " la cuenta de {$nombre}",
            $solo === ['password'] => $propia ? 'Cambió su contraseña' : "Cambió la contraseña de {$nombre}",
            $propia => 'Editó su cuenta',
            default => "Editó la cuenta de {$nombre}",
        };

        // Lo que la frase ya dice no se repite abajo
        $sinRepetir = in_array($solo, [['activo'], ['password']], true) ? [] : $lineas;

        Bitacora::anotar('cuentas', $descripcion, $usuario, $sinRepetir);
    }

    public static function rolCambiado(User $usuario, ?string $antes, ?string $despues): void
    {
        if ($antes === $despues) {
            return;
        }

        Bitacora::anotar('cuentas', 'Cambió el rol de ' . $usuario->name, $usuario, [
            Bitacora::cambio('Rol', Permisos::ROLES[$antes] ?? $antes, Permisos::ROLES[$despues] ?? $despues),
        ]);
    }

    /** El superusuario quitó un bloqueo por contraseñas equivocadas (BloqueoCuentas::quitar). */
    public static function bloqueoQuitado(string $correo): void
    {
        $cuenta = User::query()->whereRaw('LOWER(email) = ?', [$correo])->first();

        Bitacora::anotar(
            'cuentas',
            $cuenta ? 'Quitó el bloqueo de la cuenta de ' . $cuenta->name : 'Quitó el bloqueo del correo ' . $correo,
            $cuenta,
        );
    }

    private static function rolDe(User $usuario): string
    {
        $rol = $usuario->roles()->pluck('name')->first();

        return Permisos::ROLES[$rol] ?? (string) $rol;
    }

    private static function estado(mixed $activo): string
    {
        return (bool) $activo ? 'activa' : 'desactivada';
    }
}
