<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las distancias por calle desde la oficina que ya se le pidieron a openrouteservice
 * (mira App\Services\RutaPorCalle). Se guardan para no pedir dos veces la misma ruta:
 * el mapa se actualiza solo cada pocos segundos y el servicio da un número limitado de rutas por día.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('distancias_calle', function (Blueprint $table) {
            $table->id();
            // Desde dónde se midió (la oficina). Si algún día la oficina se muda, las rutas viejas no valen
            $table->string('desde', 30);
            // El destino, redondeado a 5 decimales (un metro): el mismo lugar usa la misma ruta
            $table->decimal('lat', 9, 5);
            $table->decimal('lng', 9, 5);
            $table->unsignedInteger('metros');
            $table->unsignedInteger('segundos')->nullable();
            $table->timestamps();

            $table->unique(['desde', 'lat', 'lng']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distancias_calle');
    }
};
