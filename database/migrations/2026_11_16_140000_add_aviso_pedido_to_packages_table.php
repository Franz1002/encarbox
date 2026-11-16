<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Para avisar en el panel cuando el aviso de WhatsApp no le llega al destinatario: sin ese
 * mensaje no se entera de que tiene un paquete. Igual que con el comprobante del remitente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            // Cuándo se pidió avisarle al destinatario por WhatsApp (al registrar o al reenviar)
            $table->timestamp('aviso_pedido_at')->nullable();
            // Si no llegó, el panel lo avisa hasta que alguien lo resuelve o quita el aviso
            $table->timestamp('aviso_cerrado_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn(['aviso_pedido_at', 'aviso_cerrado_at']);
        });
    }
};
