<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La cuenta que nadie más puede cambiar (la de Franz): ni su contraseña, ni su correo, ni su rol,
 * ni desactivarla. La migración no marca a nadie: eso se hace en el servidor con
 * `php artisan usuario:superusuario correo`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('superusuario')->default(false)->after('activo');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('superusuario');
        });
    }
};
