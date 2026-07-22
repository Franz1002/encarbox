<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('packages', function (Blueprint $table) {
            $table->id();
            $table->string('codigo')->unique();

            $table->string('remitente_nombre');
            $table->string('remitente_telefono');

            $table->string('destinatario_nombre');
            $table->string('destinatario_telefono');

            $table->text('descripcion');
            $table->string('ubicacion')->nullable(); // ej: "Local 25"
            $table->decimal('costo_almacenaje', 8, 2)->default(0);

            $table->enum('estado', ['pendiente', 'entregado', 'abandonado'])->default('pendiente');

            $table->foreignId('registrado_por')->constrained('users');
            $table->foreignId('entregado_por')->nullable()->constrained('users');
            $table->timestamp('fecha_entrega')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('packages');
    }
};
