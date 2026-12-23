<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Orden del chat para el personal (D, 23 de diciembre, a pedido de Franz): en `whatsapp_vistos` (la marca de hasta
 * cuándo se leyó cada conversación), tres columnas más: si se marcó «no leída» a mano, cuándo se fijó arriba y una nota
 * interna que el cliente no ve. Vacías al empezar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_vistos', function (Blueprint $table): void {
            $table->boolean('no_leido')->default(false)->after('visto_at');
            $table->timestamp('fijado_at')->nullable()->after('no_leido');
            $table->text('nota')->nullable()->after('fijado_at');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_vistos', function (Blueprint $table): void {
            $table->dropColumn(['no_leido', 'fijado_at', 'nota']);
        });
    }
};
