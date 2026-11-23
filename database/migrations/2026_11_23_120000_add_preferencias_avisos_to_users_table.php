<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué avisos quiere cada persona (23 de noviembre, a pedido de Franz): por grupos, en la campana y en el celular, y si
 * la campana suena (App\Support\PreferenciasAvisos). Vacía, como hasta ahora: todo encendido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // {"campana": {"domicilios": true, "mensajes": false, "impresora": true}, "celular": {"domicilios": true}, "sonido": true}
            $table->json('preferencias_avisos')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('preferencias_avisos');
        });
    }
};
