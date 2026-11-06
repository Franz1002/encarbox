<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->string('retirado_por', 120)->nullable()->after('fecha_entrega');
            $table->string('retirado_por_ci', 20)->nullable()->after('retirado_por');
            $table->unsignedSmallInteger('dias_almacenaje')->nullable()->after('retirado_por_ci');
            $table->decimal('recargo_cobrado', 10, 2)->default(0)->after('dias_almacenaje');
            $table->string('metodo_pago_entrega', 10)->nullable()->after('recargo_cobrado');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn([
                'retirado_por',
                'retirado_por_ci',
                'dias_almacenaje',
                'recargo_cobrado',
                'metodo_pago_entrega',
            ]);
        });
    }
};