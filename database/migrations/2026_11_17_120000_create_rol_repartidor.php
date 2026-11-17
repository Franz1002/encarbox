<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * El rol de repartidor (plan de seguridad del 17 de noviembre de 2026): solo Mi ruta y sus entregas
 * a domicilio. No cambia el rol de nadie: a quien reparta se lo pone un administrador en Usuarios.
 */
return new class extends Migration
{
    public function up(): void
    {
        Role::findOrCreate('repartidor', 'web');

        // Spatie guarda los roles en caché: que se vea el nuevo sin esperar
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Solo si nadie lo tiene: bajar la migración no deja a una persona sin rol
        $rol = Role::query()->where('name', 'repartidor')->where('guard_name', 'web')->first();

        if ($rol !== null && ! $rol->users()->exists()) {
            $rol->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
