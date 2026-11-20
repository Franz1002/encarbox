<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El recordatorio de los 7 días sin recoger (App\Services\PaquetesSinRecoger): cuando un paquete de
 * "Retiro en oficina" cumple 7 días, el panel lo avisa, el personal le escribe al destinatario por WhatsApp
 * y toca "Ya le escribí". Aquí queda quién le escribió y cuándo; con eso el paquete deja de contarse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->timestamp('recordatorio_at')->nullable();
            // Las cuentas no se borran, se desactivan. Si alguna vez se borrara una, queda la fecha sin el nombre
            $table->foreignId('recordatorio_por')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropForeign(['recordatorio_por']);
            $table->dropColumn(['recordatorio_at', 'recordatorio_por']);
        });
    }
};
