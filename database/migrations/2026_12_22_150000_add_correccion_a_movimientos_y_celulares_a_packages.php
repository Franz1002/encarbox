<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corregir un gasto o un retiro mal anotado (App\Services\SalidasCaja::corregir, 22 de diciembre): qué movimiento corrige
 * y si lo corregido es un gasto o un retiro. Y los índices de los dos celulares de un paquete: por ellos se buscan los
 * del vendedor (su página) y los del cliente (cada mensaje de WhatsApp y cada registro), y sin índice se leía la tabla
 * entera cada vez. No cambia ningún dato.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movimientos', function (Blueprint $table) {
            $table->foreignId('corrige_id')->nullable()->constrained('movimientos')->nullOnDelete();
            $table->string('salida', 10)->nullable(); // gasto | retiro
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->index('remitente_telefono');
            $table->index('destinatario_telefono');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropIndex(['remitente_telefono']);
            $table->dropIndex(['destinatario_telefono']);
        });

        Schema::table('movimientos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('corrige_id');
            $table->dropColumn('salida');
        });
    }
};
