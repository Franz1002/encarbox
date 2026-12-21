<?php

use App\Services\Sucursales;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La sucursal de cada cuenta (V4, parte 4a, 21 de diciembre, a pedido de Franz). Vacía es «Todas»: solo un administrador
 * (el general). Caja y los repartidores siempre son de una.
 *
 * Las cuentas de ese día: los administradores quedan en «Todas» y caja y los repartidores en la principal (Cochabamba),
 * así nadie pierde nada de lo que hacía (Sucursales::asignarCuentas). No cambia el rol de nadie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('sucursal_id')->nullable()->after('activo')->constrained('sucursales')->nullOnDelete();
        });

        Sucursales::asignarCuentas();
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sucursal_id');
        });
    }
};
