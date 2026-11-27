<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Pedir recojo» desde el enlace del vendedor (27 de noviembre, a pedido de Franz; App\Services\PedirRecojo): el
 * vendedor pide que pasen por sus paquetes y queda como un recojo más, sin repartidor, hasta que la oficina elige
 * quién va. Solo agrega columnas vacías: los recojos de antes los programó el personal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recojos', function (Blueprint $table) {
            // Cuándo lo pidió el vendedor desde su enlace (null: lo programó la oficina)
            $table->timestamp('pedido_at')->nullable();
            // «manana», «tarde» o null (a cualquier hora)
            $table->string('franja', 10)->nullable();
            // Cuántos paquetes dijo que son
            $table->unsignedSmallInteger('paquetes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recojos', function (Blueprint $table) {
            $table->dropColumn(['pedido_at', 'franja', 'paquetes']);
        });
    }
};
