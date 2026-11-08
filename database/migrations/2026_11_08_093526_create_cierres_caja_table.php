<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cierres_caja', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_nombre', 120)->nullable();

            // El período cubre los movimientos con id > desde_id y id <= hasta_id.
            // desde_id es único: dos cierres no pueden empezar en el mismo punto.
            $table->unsignedBigInteger('desde_id')->unique();
            $table->unsignedBigInteger('hasta_id');
            $table->dateTime('primer_fecha')->nullable();
            $table->dateTime('ultima_fecha')->nullable();
            $table->unsignedInteger('movimientos')->default(0);

            $table->decimal('fondo_inicial', 10, 2)->default(0);
            $table->decimal('efectivo_cobrado', 10, 2)->default(0);
            $table->decimal('efectivo_esperado', 10, 2)->default(0);
            $table->decimal('efectivo_contado', 10, 2)->default(0);
            $table->decimal('diferencia', 10, 2)->default(0);
            $table->decimal('retiro', 10, 2)->default(0);
            $table->decimal('fondo_final', 10, 2)->default(0);

            $table->decimal('qr_esperado', 10, 2)->default(0);
            $table->decimal('qr_verificado', 10, 2)->nullable();
            $table->decimal('qr_diferencia', 10, 2)->nullable();

            $table->string('nota', 255)->nullable();
            $table->json('resumen')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cierres_caja');
    }
};