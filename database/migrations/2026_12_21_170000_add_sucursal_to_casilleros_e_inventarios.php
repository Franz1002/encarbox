<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los casilleros y el inventario de cada sucursal (V4, parte 4d, 21 de diciembre; Franz eligió 1A, 2A, 3A y 4A): cada
 * oficina tiene su mueble y hace su inventario. El mueble y los inventarios de ese día son de la principal (Cochabamba).
 *
 * Las otras sucursales (Quillacollo) reciben una copia del mueble de Cochabamba, con sus ajustes y el automático
 * encendido (Sucursales::copiarMueble): allá están haciendo las mismas etiquetas.
 *
 * El código de un casillero era único en toda la tabla: ahora es único por sucursal, así Quillacollo puede tener su
 * propio «B4» (4A). No toca los paquetes: su casillero sigue en packages.ubicacion, y cada paquete ya tiene su sucursal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('casilleros', function (Blueprint $table) {
            $table->foreignId('sucursal_id')->nullable()->after('id')->constrained('sucursales')->nullOnDelete();
        });

        Schema::table('inventarios', function (Blueprint $table) {
            $table->foreignId('sucursal_id')->nullable()->after('id')->constrained('sucursales')->nullOnDelete();
        });

        $principal = DB::table('sucursales')->where('principal', true)->value('id');

        if ($principal !== null) {
            DB::table('casilleros')->whereNull('sucursal_id')->update(['sucursal_id' => $principal]);
            DB::table('inventarios')->whereNull('sucursal_id')->update(['sucursal_id' => $principal]);
        }

        Schema::table('casilleros', function (Blueprint $table) {
            $table->dropUnique(['codigo']);
            $table->unique(['sucursal_id', 'codigo']);
        });
        // Las otras sucursales (Quillacollo) con el mismo mueble que Cochabamba, funcionando en automático (Franz: están
        // haciendo las mismas etiquetas). Desde ahí, cada una cambia el suyo
        foreach (DB::table('sucursales')->where('principal', false)->pluck('id') as $sucursal) {
            \App\Services\Sucursales::copiarMueble((int) $sucursal);
        }
    }

    public function down(): void
    {
        Schema::table('casilleros', function (Blueprint $table) {
            $table->dropUnique(['sucursal_id', 'codigo']);
            $table->unique('codigo');
            $table->dropConstrainedForeignId('sucursal_id');
        });

        Schema::table('inventarios', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sucursal_id');
        });
    }
};
