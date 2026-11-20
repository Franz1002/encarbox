<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Marca la cuenta del superusuario: la que nadie más puede cambiar (ni su contraseña, ni su correo,
 * ni su rol) ni desactivar. Él sí puede, desde Usuarios o Mi cuenta.
 *
 * Se hace aquí, en la consola del servidor, a propósito: desde el panel nadie puede ponerse ni quitarse
 * esta marca, ni siquiera un administrador. No pregunta nada mientras corre (en el hosting no hay
 * terminal interactiva para eso): todo va en la línea del comando.
 */
class UsuarioSuperusuario extends Command
{
    protected $signature = 'usuario:superusuario
        {correo? : El correo con el que inicia sesión la cuenta. Sin correo, muestra las cuentas}
        {--quitar : Le quita la marca de superusuario}';

    protected $description = 'Marca la cuenta que nadie más puede cambiar ni desactivar (o se la quita con --quitar)';

    public function handle(): int
    {
        $correo = trim((string) $this->argument('correo'));

        if ($correo === '') {
            $this->table(
                ['Nombre', 'Correo', 'Rol', 'Activa', 'Superusuario'],
                User::query()->with('roles')->orderBy('name')->get()->map(fn (User $u): array => [
                    $u->name,
                    $u->email,
                    $u->roles->pluck('name')->join(', '),
                    $u->activo ? 'sí' : 'no',
                    $u->superusuario ? 'sí' : '',
                ])->all(),
            );
            $this->line('Para marcar una: php artisan usuario:superusuario correo@de.la.cuenta');

            return self::SUCCESS;
        }

        // El correo se compara sin importar mayúsculas: en MySQL ya es así, en otras bases no
        $usuario = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($correo)])->first();

        if (! $usuario) {
            $this->error("No hay ninguna cuenta con el correo {$correo}.");

            return self::FAILURE;
        }

        if ($this->option('quitar')) {
            $usuario->forceFill(['superusuario' => false])->save();
            $this->info("Listo: {$usuario->name} ya no es superusuario.");

            return self::SUCCESS;
        }

        // Un superusuario desactivado no podría entrar, y nadie más podría activarlo: queda activo.
        // Y es administrador: si no, no vería Usuarios
        $usuario->forceFill(['superusuario' => true, 'activo' => true])->save();

        if (! $usuario->hasRole('admin')) {
            $usuario->syncRoles(['admin']);
        }

        $this->info("Listo: {$usuario->name} es superusuario.");
        $this->line('Nadie más puede cambiar su contraseña, su correo ni su rol, ni desactivar su cuenta. Él sí, desde Usuarios o Mi cuenta.');

        return self::SUCCESS;
    }
}
