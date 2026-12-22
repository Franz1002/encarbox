<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que una vendedora pide sobre un paquete suyo, desde su página (App\Services\SolicitudesPaquete, 22 de diciembre): que
 * se corrija el celular de su cliente o que se lo devuelvan. Nada cambia hasta que la oficina lo confirma. Tabla nueva y
 * vacía: no toca ningún dato.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitudes_paquete', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_id')->constrained('packages')->cascadeOnDelete();
            $table->foreignId('vendedor_id')->constrained('vendedores')->cascadeOnDelete();
            $table->string('tipo', 10); // celular | devolver
            $table->string('celular', 20)->nullable();
            $table->string('nota', 160)->nullable();
            $table->string('estado', 12)->default('pendiente'); // pendiente | aceptada | rechazada | cancelada
            $table->string('respuesta', 160)->nullable();
            $table->foreignId('atendida_por')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('atendida_at')->nullable();
            $table->timestamps();
            $table->index(['estado', 'tipo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitudes_paquete');
    }
};
