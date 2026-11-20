<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El comprobante del remitente pasa a ser opcional en cada registro: impreso, por WhatsApp,
 * los dos o ninguno. Hace falta saber cuándo se pidió por WhatsApp (para avisar si no llegó)
 * y recordar lo que eligió cada persona la última vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            // Van en el primer paquete del recibo, igual que el mensaje del comprobante.
            // Cuándo se pidió enviarlo por WhatsApp (al registrar o con "Enviar comprobante")
            $table->timestamp('comprobante_pedido_at')->nullable();
            // Si no llegó, el panel lo avisa hasta que alguien lo resuelve o quita el aviso
            $table->timestamp('comprobante_aviso_cerrado_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            // Lo que marcó la última vez al registrar: {"imprimir": true, "whatsapp": false}
            $table->json('opciones_registro')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn(['comprobante_pedido_at', 'comprobante_aviso_cerrado_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('opciones_registro');
        });
    }
};
