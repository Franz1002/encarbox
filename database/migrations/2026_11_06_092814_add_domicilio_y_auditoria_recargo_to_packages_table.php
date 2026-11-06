<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->boolean('domicilio')->default(false)->after('fragil');
            $table->text('domicilio_direccion')->nullable()->after('domicilio');
            $table->decimal('domicilio_monto', 10, 2)->nullable()->after('domicilio_direccion');
            $table->string('domicilio_repartidor', 80)->nullable()->after('domicilio_monto');
            $table->decimal('recargo_calculado', 10, 2)->nullable()->after('recargo_cobrado');
            $table->string('recargo_motivo', 160)->nullable()->after('recargo_calculado');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn([
                'domicilio',
                'domicilio_direccion',
                'domicilio_monto',
                'domicilio_repartidor',
                'recargo_calculado',
                'recargo_motivo',
            ]);
        });
    }
};