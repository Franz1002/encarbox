<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las tiendas que dejaron sus datos para cuando abra una sucursal («Quillacollo, muy pronto», 22 de diciembre, a pedido
 * de Franz; App\Services\ProximaSucursal). Van en la misma lista que las solicitudes de vendedor, con el estado
 * «en_espera» y la sucursal que esperan. Las que ya había quedan igual, sin sucursal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('solicitudes_vendedor', function (Blueprint $table) {
            $table->foreignId('sucursal_id')->nullable()->after('zona')->constrained('sucursales')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('solicitudes_vendedor', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sucursal_id');
        });
    }
};
