<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los talones se pegan en los paquetes: si se registran desde la calle con la oficina cerrada,
 * tienen que salir igual cuando se abra la ventana de la impresora, aunque hayan pasado horas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('impresiones', function (Blueprint $table) {
            // Con esta marca el ticket no vence a las pocas horas: espera a que la oficina lo pida
            $table->boolean('sin_vencer')->default(false)->after('estado');
        });
    }

    public function down(): void
    {
        Schema::table('impresiones', function (Blueprint $table) {
            $table->dropColumn('sin_vencer');
        });
    }
};
