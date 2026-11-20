<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El remitente que paga el almacenaje al dejar el paquete (20 de noviembre, a pedido de Franz; App\Services\PagoRemitente):
 * cuánto pagó (la tarifa, los primeros 7 días) y cómo. Columnas vacías: no cambia ningún paquete de antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->decimal('remitente_pago', 8, 2)->default(0)->after('almacenaje_pagado');
            $table->string('remitente_pago_metodo', 20)->nullable()->after('remitente_pago');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn(['remitente_pago', 'remitente_pago_metodo']);
        });
    }
};
