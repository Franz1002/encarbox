<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El traslado entre oficinas (App\Services\Traslados; V4, paso 6, 21 de diciembre, a pedido de Franz): un paquete que se
 * deja en Cochabamba para recogerlo en Quillacollo. El estado suma «en_camino» (al final de la lista: en MySQL y MariaDB
 * eso no reescribe la tabla) y quedan de qué oficina salió, cuándo llegó y quién lo recibió. No cambia ningún paquete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->enum('estado', ['pendiente', 'entregado', 'abandonado', 'devuelto', 'en_camino'])->default('pendiente')->change();
            // La oficina donde se dejó; vacía si se recoge en la misma (packages.sucursal_id es donde se recoge)
            $table->foreignId('sucursal_origen_id')->nullable()->constrained('sucursales')->nullOnDelete();
            // Desde aquí se cuenta el almacenaje de uno que viajó; vacía si no viajó (se cuenta desde el registro)
            $table->timestamp('llego_at')->nullable();
            $table->foreignId('recibido_por')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // Lo que iba en camino vuelve a esperar en una oficina, antes de quitar el valor de la lista
        DB::table('packages')->where('estado', 'en_camino')->update(['estado' => 'pendiente']);

        Schema::table('packages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sucursal_origen_id');
            $table->dropConstrainedForeignId('recibido_por');
            $table->dropColumn('llego_at');
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->enum('estado', ['pendiente', 'entregado', 'abandonado', 'devuelto'])->default('pendiente')->change();
        });
    }
};
