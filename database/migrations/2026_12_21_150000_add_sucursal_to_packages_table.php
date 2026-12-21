<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La sucursal de cada paquete (V4, parte 4b, 21 de diciembre, a pedido de Franz): cada oficina ve y entrega solo lo
 * suyo (App\Services\Sucursales::filtro). Todos los paquetes de ese día pasan a la principal (Cochabamba).
 *
 * Y la sucursal que el administrador general eligió mirar en el selector de arriba (users.sucursal_vista_id): vacía es
 * «Todas».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->foreignId('sucursal_id')->nullable()->after('id')->constrained('sucursales')->nullOnDelete();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('sucursal_vista_id')->nullable()->after('sucursal_id')->constrained('sucursales')->nullOnDelete();
        });

        $principal = DB::table('sucursales')->where('principal', true)->value('id');

        if ($principal !== null) {
            DB::table('packages')->whereNull('sucursal_id')->update(['sucursal_id' => $principal]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sucursal_vista_id');
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sucursal_id');
        });
    }
};
