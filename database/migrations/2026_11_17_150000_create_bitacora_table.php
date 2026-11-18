<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La bitácora (plan de seguridad del 17 de noviembre de 2026; la ve solo el superusuario): quién cambió qué
 * en las cuentas, los paquetes, los cobros y los ajustes. Se guarda un año (App\Models\Bitacora).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bitacora', function (Blueprint $table) {
            $table->id();
            $table->timestamp('created_at')->nullable()->index();
            // Quién lo hizo; vacío si fue desde el servidor (un comando, sin sesión)
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // cuentas, paquetes, cobros o ajustes (Bitacora::AREAS)
            $table->string('area', 20)->index();
            // "Cambió el rol de Ana Pérez"
            $table->string('descripcion', 255);
            // La cuenta o el paquete. Puede ya no existir (un paquete borrado): la descripción lo nombra igual
            $table->nullableMorphs('sujeto');
            // Lo que cambió, ya en palabras: [{campo, antes, despues}] o [{campo, valor}]. Nunca una contraseña
            $table->json('cambios')->nullable();
            $table->string('ip', 45)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bitacora');
    }
};
