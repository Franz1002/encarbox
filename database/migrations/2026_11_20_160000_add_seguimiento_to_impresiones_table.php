<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La página "Impresora" (20 de noviembre): "Volver a imprimir" un ticket que no salió y "Quitar" uno que ya no hace
 * falta. Se guarda quién lo hizo y cuándo, sin pisar cuándo se armó el ticket (lo dice la página, y el talón lleva el
 * casillero de ese momento). Un ticket quitado queda con el estado "quitada" y se borra a los 2 días, como los demás.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('impresiones', function (Blueprint $table) {
            // Cuándo y quién lo volvió a poner en la fila: desde ahí cuenta la espera para vencer
            $table->timestamp('otra_vez_at')->nullable()->after('impresa_at');
            $table->foreignId('otra_vez_por')->nullable()->after('otra_vez_at');
            // Quién lo quitó (cuándo: updated_at)
            $table->foreignId('quitada_por')->nullable()->after('otra_vez_por');
        });
    }

    public function down(): void
    {
        Schema::table('impresiones', function (Blueprint $table) {
            $table->dropColumn(['otra_vez_at', 'otra_vez_por', 'quitada_por']);
        });
    }
};
