<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dónde se entregó un domicilio: la ubicación del celular de quien lo entregó, tomada al tocar
 * "Confirmar entrega" (mira App\Support\LugarDeEntrega). Vacía en las entregas en la oficina,
 * en las que se confirmaron desde una computadora y si el celular no dio la ubicación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->decimal('entrega_lat', 10, 7)->nullable()->after('fecha_entrega');
            $table->decimal('entrega_lng', 10, 7)->nullable()->after('entrega_lat');
            // Qué tan exacta era, en metros, según el celular
            $table->unsignedInteger('entrega_exactitud')->nullable()->after('entrega_lng');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn(['entrega_lat', 'entrega_lng', 'entrega_exactitud']);
        });
    }
};
