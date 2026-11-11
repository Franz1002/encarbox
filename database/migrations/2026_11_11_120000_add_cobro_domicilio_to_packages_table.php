<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cobro del domicilio por adelantado (QR): cuándo se cobró, hasta cuándo puede pagar,
 * cuándo pagó y cuánto almacenaje quedó pagado por adelantado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dateTime('domicilio_cobrado_at')->nullable()->after('domicilio_monto');
            $table->dateTime('domicilio_vence_at')->nullable()->after('domicilio_cobrado_at');
            $table->dateTime('domicilio_pagado_at')->nullable()->after('domicilio_vence_at');
            $table->string('domicilio_pago_ref', 120)->nullable()->after('domicilio_pagado_at');
            $table->decimal('domicilio_almacenaje', 8, 2)->nullable()->after('domicilio_pago_ref');
            $table->decimal('almacenaje_pagado', 8, 2)->default(0)->after('domicilio_almacenaje');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn([
                'domicilio_cobrado_at',
                'domicilio_vence_at',
                'domicilio_pagado_at',
                'domicilio_pago_ref',
                'domicilio_almacenaje',
                'almacenaje_pagado',
            ]);
        });
    }
};