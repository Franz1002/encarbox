<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los pedidos que un vendedor anota en su enlace antes de traerlos (App\Services\PedidosVendedor; lo eligió Franz el
 * 27 de noviembre): solo el nombre del destinatario, su celular y qué es. Al registrarlos en la oficina se traen al
 * formulario y quedan unidos a su paquete. Tabla nueva y vacía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pedidos_vendedor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendedor_id')->constrained('vendedores')->cascadeOnDelete();
            $table->string('destinatario_nombre', 120);
            // Como en los paquetes: +591… (App\Support\Telefono)
            $table->string('destinatario_telefono', 20);
            $table->string('descripcion', 120);
            // pendiente (por traer) o registrado (ya es un paquete)
            $table->string('estado', 12)->default('pendiente');
            $table->foreignId('package_id')->nullable()->constrained('packages')->nullOnDelete();
            $table->timestamp('registrado_at')->nullable();
            $table->timestamps();

            $table->index(['vendedor_id', 'estado']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pedidos_vendedor');
    }
};
