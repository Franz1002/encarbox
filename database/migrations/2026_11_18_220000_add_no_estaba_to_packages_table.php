<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuándo y quién marcó "No estaba" en un domicilio, para el reporte de domicilios (App\Services\ReporteDomicilios;
 * lo aprobó Franz el 18 de noviembre). Antes solo quedaba el estado del paquete: los de antes no se pueden
 * recuperar. Si un paquete vuelve a salir y otra vez no está, queda la última vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->timestamp('domicilio_no_estaba_at')->nullable();
            // Las cuentas no se borran, se desactivan. Si alguna vez se borrara una, queda la fecha sin el nombre
            $table->foreignId('domicilio_no_estaba_por')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropForeign(['domicilio_no_estaba_por']);
            $table->dropColumn(['domicilio_no_estaba_at', 'domicilio_no_estaba_por']);
        });
    }
};
