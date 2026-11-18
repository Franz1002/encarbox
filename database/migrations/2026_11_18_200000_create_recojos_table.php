<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los recojos (parte 5 del plan; lo aprobó Franz el 18 de noviembre): ir a buscar los paquetes de un vendedor.
 * Se programan en Vendedores con el día y quién va, y salen como paradas en Mi ruta (App\Services\Recojos). La
 * ubicación es del vendedor, se guarda una sola vez y no es obligatoria: si falta, se coordina por WhatsApp y se
 * marca después.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendedores', function (Blueprint $table) {
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('direccion')->nullable();
        });

        Schema::create('recojos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendedor_id')->constrained('vendedores')->cascadeOnDelete();
            $table->date('fecha');
            $table->foreignId('repartidor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('nota')->nullable();
            // pendiente, recogido o cancelado
            $table->string('estado', 20)->default('pendiente');
            $table->timestamp('recogido_at')->nullable();
            $table->foreignId('recogido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('programado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['estado', 'fecha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recojos');

        Schema::table('vendedores', function (Blueprint $table) {
            $table->dropColumn(['lat', 'lng', 'direccion']);
        });
    }
};
