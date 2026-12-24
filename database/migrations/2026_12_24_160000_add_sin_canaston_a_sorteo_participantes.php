<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Por el canastón participan también los que ganaron un vaso (24 de diciembre, a pedido de Franz). Si a uno de ellos se le
 * anula solo el canastón, conserva su vaso y queda marcado aquí para no volver a salir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sorteo_participantes', fn (Blueprint $table) => $table->boolean('sin_canaston')->default(false)->after('premio'));
    }

    public function down(): void
    {
        Schema::table('sorteo_participantes', fn (Blueprint $table) => $table->dropColumn('sin_canaston'));
    }
};
