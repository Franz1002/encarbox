<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El sorteo también para quienes no son clientes (24 de diciembre, a pedido de Franz): la casilla de cada sorteo, apagada
 * al empezar, y si cada participante era cliente cuando entró (para el personal; no cambia su probabilidad).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sorteos', fn (Blueprint $table) => $table->boolean('para_todos')->default(false)->after('abierto'));
        Schema::table('sorteo_participantes', fn (Blueprint $table) => $table->boolean('es_cliente')->default(true)->after('nombre'));
    }

    public function down(): void
    {
        Schema::table('sorteos', fn (Blueprint $table) => $table->dropColumn('para_todos'));
        Schema::table('sorteo_participantes', fn (Blueprint $table) => $table->dropColumn('es_cliente'));
    }
};
