<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mandar a otra sucursal un paquete que ya espera en la oficina (App\Services\Traslados::mandar; lo pidió Franz el 22 de
 * diciembre). Su almacenaje sigue contando desde antes de viajar, así que hay que guardar desde cuándo. No cambia ningún
 * paquete: con las dos columnas vacías, todo se cuenta como hasta ahora.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->timestamp('almacenaje_desde')->nullable();
            // Cuándo salió; vacía si viaja desde que se registró
            $table->timestamp('salio_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn(['almacenaje_desde', 'salio_at']);
        });
    }
};
