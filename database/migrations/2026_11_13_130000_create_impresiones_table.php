<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tickets en espera de salir por la térmica. Solo se usa con el sistema en el hosting
 * (IMPRESION=cola): la PC de la oficina los pide, los imprime y avisa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('impresiones', function (Blueprint $table) {
            $table->id();
            // Qué es, para mostrarlo en la ventana de la PC de la oficina: "Recibo R-00012 con 2 talones"
            $table->string('descripcion', 160);
            // El ticket ya armado para la impresora (órdenes ESC/POS), en base64
            $table->longText('datos');
            // pendiente, impresa, fallida (no se pudo después de varios intentos) o vencida (esperó demasiado)
            $table->string('estado', 12)->default('pendiente');
            $table->unsignedSmallInteger('intentos')->default(0);
            $table->string('error')->nullable();
            // Quién lo pidió
            $table->foreignId('user_id')->nullable();
            $table->timestamp('impresa_at')->nullable();
            $table->timestamps();

            $table->index(['estado', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('impresiones');
    }
};
