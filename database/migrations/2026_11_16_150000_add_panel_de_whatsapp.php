<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Para el módulo WhatsApp del panel (Conversaciones y Costos y límite): lo que Meta dice de cada
 * mensaje (si lo cobró y en qué categoría), quién respondió desde el panel y hasta dónde se leyó
 * cada conversación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            // Lo avisa Meta junto con el estado del mensaje. Null: todavía no avisó (o es un mensaje anterior)
            $table->boolean('cobrado')->nullable();
            // utility, marketing, authentication, service
            $table->string('categoria', 30)->nullable();
            // Quién lo escribió, si salió del panel (Conversaciones). user_id es otra cosa: el identificador de Meta
            $table->foreignId('enviado_por')->nullable();
        });

        Schema::create('whatsapp_vistos', function (Blueprint $table) {
            // El celular como llega de Meta: 59170000000
            $table->string('telefono', 20)->primary();
            // Hasta cuándo alguien del personal leyó esa conversación en el panel
            $table->timestamp('visto_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_vistos');

        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            $table->dropColumn(['cobrado', 'categoria', 'enviado_por']);
        });
    }
};
