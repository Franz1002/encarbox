<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuándo salió en ruta un domicilio (al tocar "Salir a ruta" en Mi ruta). Lo muestra el seguimiento del
 * paquete en la web (App\Services\SeguimientoPaquete): "En camino desde las 10:15". Los que ya están en ruta
 * al subir esto quedan sin hora, y la página lo dice sin ella.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->timestamp('domicilio_en_ruta_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn('domicilio_en_ruta_at');
        });
    }
};
