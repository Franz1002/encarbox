<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dónde está cada persona que salió a entregar, para verla en el Mapa de domicilios.
 * Una fila por persona con su última ubicación: no se guarda el recorrido, y la fila se borra
 * cuando ya no le queda nada en ruta (mira App\Services\UbicacionEnVivo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('posiciones_repartidor', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            // Qué tan exacta es, en metros, según el celular: con GPS suele ser de 5 a 30; sin GPS, cientos
            $table->unsignedInteger('exactitud')->nullable();
            // updated_at es cuándo llegó la última: con eso el mapa dice "hace 2 min"
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('posiciones_repartidor');
    }
};
