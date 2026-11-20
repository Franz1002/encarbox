<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->decimal('domicilio_lat', 10, 7)->nullable()->after('domicilio_direccion');
            $table->decimal('domicilio_lng', 10, 7)->nullable()->after('domicilio_lat');
            // esperando_ubicacion | esperando_referencia | solicitado | confirmado
            $table->string('domicilio_estado', 30)->nullable()->after('domicilio_lng');
            $table->date('domicilio_fecha')->nullable()->after('domicilio_estado');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {

            $table->dropColumn(['domicilio_lat', 'domicilio_lng', 'domicilio_estado', 'domicilio_fecha']);
        });
    }
};