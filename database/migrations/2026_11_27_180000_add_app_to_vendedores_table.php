<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quién usa la app de su página (27 de noviembre, a pedido de Franz): cuándo instaló su página en el celular y cuándo
 * la abrió por última vez desde el ícono. Lo cuenta la propia página (public/js/vendedor-instalar.js) y se ve en
 * Vendedores. Solo agrega columnas vacías: de antes no se sabe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendedores', function (Blueprint $table) {
            // La última vez que el navegador avisó que la instaló
            $table->timestamp('app_instalada_at')->nullable();
            // La última vez que la abrió desde el ícono (como app, no desde el enlace)
            $table->timestamp('app_abierta_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vendedores', function (Blueprint $table) {
            $table->dropColumn(['app_instalada_at', 'app_abierta_at']);
        });
    }
};
