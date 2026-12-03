<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los errores del sistema (3 de diciembre, a pedido de Franz): uno por tipo de error, con cuántas veces pasó, para que
 * el superusuario los vea en la campana y en Seguridad → Errores sin buscar en el registro por SSH (App\Services\ErroresSistema).
 * Solo crea la tabla, vacía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('errores_sistema', function (Blueprint $table) {
            $table->id();
            // Qué error es: la clase y dónde pasó (no el mensaje, que cambia con los datos)
            $table->string('huella', 64)->index();
            $table->string('clase', 190);
            $table->string('mensaje', 500);
            $table->string('archivo', 255)->nullable();
            $table->unsignedInteger('linea')->nullable();
            // Dónde estaba la persona (solo la ruta, sin lo de después del «?») o «Consola / cola»
            $table->string('donde', 255)->nullable();
            $table->unsignedInteger('veces')->default(1);
            $table->timestamp('primera_at')->nullable();
            $table->timestamp('ultima_at')->nullable()->index();
            $table->timestamp('resuelto_at')->nullable()->index();
            $table->foreignId('resuelto_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('errores_sistema');
    }
};
