<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El aviso de los 30 días al vendedor (App\Services\PlazoCustodia; lo eligió Franz el 27 de noviembre): cuando un
 * paquete de "Retiro en oficina" cumple el plazo de custodia, el personal le escribe al remitente por WhatsApp y toca
 * "Ya le escribí". Aquí queda cuándo y quién; desde ahí corren los 15 días después de los cuales el administrador lo
 * puede dar por abandonado, y cuándo y quién lo hizo. Columnas vacías: no cambia ningún paquete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->timestamp('aviso_vendedor_at')->nullable();
            // Las cuentas no se borran, se desactivan. Si alguna vez se borrara una, queda la fecha sin el nombre
            $table->foreignId('aviso_vendedor_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('abandonado_at')->nullable();
            $table->foreignId('abandonado_por')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropForeign(['aviso_vendedor_por']);
            $table->dropForeign(['abandonado_por']);
            $table->dropColumn(['aviso_vendedor_at', 'aviso_vendedor_por', 'abandonado_at', 'abandonado_por']);
        });
    }
};
