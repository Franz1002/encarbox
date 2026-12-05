<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recojo grande (5 de diciembre, a pedido de Franz): un vendedor trae muchos paquetes (100) y se registran por tandas,
 * todos en un mismo recibo. Aquí queda cuántos dijo que trae, el recibo y si ya se terminó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recojos_grandes', function (Blueprint $table) {
            $table->id();
            $table->string('remitente_nombre');
            $table->string('remitente_telefono', 30);
            $table->unsignedInteger('anunciados');
            // El recibo (R-00123): lo pone el primer paquete que se registra
            $table->string('lote', 20)->nullable()->index();
            // abierto, terminado o cancelado (sin paquetes)
            $table->string('estado', 12)->default('abierto')->index();
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('terminado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('terminado_at')->nullable();
            $table->boolean('comprobante_whatsapp')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recojos_grandes');
    }
};
