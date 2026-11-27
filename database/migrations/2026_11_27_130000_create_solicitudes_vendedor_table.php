<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las solicitudes para ser vendedor que llegan desde encarbox.org/vendedores (App\Services\SolicitudesVendedor; lo eligió
 * Franz el 27 de noviembre): quien vende se anota, el personal lo verifica por WhatsApp y por su página en redes, y lo
 * aprueba (se crea su enlace) o lo rechaza. Sin foto del carnet: el carnet se le mira en persona. Tabla nueva y vacía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitudes_vendedor', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 120);
            $table->string('tienda', 120);
            // Como en los paquetes: +591… (App\Support\Telefono)
            $table->string('telefono', 20)->index();
            $table->string('que_vende', 200);
            $table->string('red_social', 255)->nullable();
            $table->string('zona', 120)->nullable();
            // pendiente, aprobada o rechazada
            $table->string('estado', 12)->default('pendiente')->index();
            $table->string('motivo', 255)->nullable();
            $table->foreignId('revisada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revisada_at')->nullable();
            $table->foreignId('vendedor_id')->nullable()->constrained('vendedores')->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitudes_vendedor');
    }
};
