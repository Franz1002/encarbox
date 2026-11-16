<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuánto se usa por día cada servicio de afuera que tiene un cupo gratis: las cargas del mapa de
 * Mapbox (50.000 al mes) y las rutas por calle de openrouteservice (2.000 al día). Con esto el panel
 * "Uso de mapas" avisa antes de pasar un límite, sin tener que entrar a la cuenta de cada servicio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('uso_servicios', function (Blueprint $table) {
            $table->id();
            $table->date('fecha');
            // mapbox (cargas del mapa) o rutas (consultas de distancia por calle)
            $table->string('servicio', 30);
            $table->unsignedInteger('cantidad')->default(0);

            $table->unique(['fecha', 'servicio']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uso_servicios');
    }
};
