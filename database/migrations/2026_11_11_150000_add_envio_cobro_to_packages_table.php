<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            // Cuándo se le envió el cobro al cliente (por WhatsApp o a mano)
            $table->dateTime('domicilio_cobro_enviado_at')->nullable()->after('domicilio_vence_at');
            // El mensaje de WhatsApp con el que salió; queda vacío si se envió a mano
            $table->string('domicilio_cobro_wamid', 191)->nullable()->after('domicilio_cobro_enviado_at');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn(['domicilio_cobro_enviado_at', 'domicilio_cobro_wamid']);
        });
    }
};
