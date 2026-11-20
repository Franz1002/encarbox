<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El resumen del mes de cada vendedor (lo eligió Franz el 20 de noviembre; App\Services\ResumenDelMes): se le envía
 * a mano desde el WhatsApp de la oficina, y "Ya se lo envié" anota quién y cuándo, uno por vendedor y por mes (queda
 * la última vez). El mes va como texto, "2026-11": así se compara igual en MySQL y en SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resumenes_enviados', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendedor_id')->constrained('vendedores')->cascadeOnDelete();
            $table->string('mes', 7);
            $table->timestamp('enviado_at');
            $table->foreignId('enviado_por')->nullable()->constrained('users')->nullOnDelete();

            $table->unique(['vendedor_id', 'mes']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resumenes_enviados');
    }
};
