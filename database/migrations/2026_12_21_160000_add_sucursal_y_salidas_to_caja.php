<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Una caja por sucursal, con sus salidas (V4, parte 4c, 21 de diciembre, a pedido de Franz: «cada sucursal su propia
 * caja»; y el contador pidió anotar los gastos y lo que se saca de la caja).
 *
 * - movimientos.sucursal_id: de qué caja es cada movimiento. Todos los de ese día pasan a la principal (Cochabamba).
 * - movimientos.categoria y movimientos.comprobante: de una salida (un gasto o un retiro), su categoría («Transporte»…)
 *   y la foto del recibo, si la hay (storage/app/private/salidas, fuera de la carpeta pública).
 * - cierres_caja.sucursal_id: de qué caja es cada cierre; los de ese día, de la principal. «desde_id» era único en toda
 *   la tabla: ahora es único por sucursal (el primer cierre de cada una empieza en 0).
 *
 * No cambia ni un monto: el libro de caja y los cierres siguen sin editarse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movimientos', function (Blueprint $table) {
            $table->foreignId('sucursal_id')->nullable()->after('id')->constrained('sucursales')->nullOnDelete();
            $table->string('categoria', 40)->nullable()->after('concepto');
            $table->string('comprobante')->nullable()->after('nota');
        });

        Schema::table('cierres_caja', function (Blueprint $table) {
            $table->foreignId('sucursal_id')->nullable()->after('id')->constrained('sucursales')->nullOnDelete();
        });

        $principal = DB::table('sucursales')->where('principal', true)->value('id');

        if ($principal !== null) {
            DB::table('movimientos')->whereNull('sucursal_id')->update(['sucursal_id' => $principal]);
            DB::table('cierres_caja')->whereNull('sucursal_id')->update(['sucursal_id' => $principal]);
        }

        Schema::table('cierres_caja', function (Blueprint $table) {
            $table->dropUnique(['desde_id']);
            $table->unique(['sucursal_id', 'desde_id']);
        });
    }

    public function down(): void
    {
        Schema::table('cierres_caja', function (Blueprint $table) {
            $table->dropUnique(['sucursal_id', 'desde_id']);
            $table->unique('desde_id');
            $table->dropConstrainedForeignId('sucursal_id');
        });

        Schema::table('movimientos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sucursal_id');
            $table->dropColumn(['categoria', 'comprobante']);
        });
    }
};
