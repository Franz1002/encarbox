<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El registro de accesos (plan de seguridad del 17 de noviembre de 2026; lo ve solo el superusuario):
 * inicios de sesión, bloqueos y sesiones cerradas, con la conexión y el equipo. Se guarda un año (App\Models\Acceso).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accesos', function (Blueprint $table) {
            $table->id();
            $table->timestamp('created_at')->nullable()->index();
            // ingreso, fallido, bloqueo, bloqueada, demasiados, desbloqueo, inactiva (Acceso::TIPOS)
            $table->string('tipo', 30)->index();
            // La cuenta, si se sabe de cuál se trata (un correo que no existe no tiene)
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Lo que se escribió para entrar: también los correos que no tienen cuenta
            $table->string('correo', 191)->nullable();
            $table->string('ip', 45)->nullable()->index();
            // "Chrome en Android" (App\Support\Navegador)
            $table->string('equipo', 120)->nullable();
            $table->string('detalle', 255)->nullable();
            $table->boolean('sospechoso')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accesos');
    }
};
