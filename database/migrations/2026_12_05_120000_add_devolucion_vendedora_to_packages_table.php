<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Devoluciones a la vendedora (5 de diciembre, a pedido de Franz): un cliente deja un producto para devolvérselo a su
 * vendedora. Se registra como un paquete más, marcado como devolución, sin costo y sin plantilla de WhatsApp
 * (App\Services\DevolucionesVendedora). Solo suma columnas vacías.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->boolean('devolucion_vendedora')->default(false)->index();
            // «Avisar a la vendedora»: quién le escribió desde el WhatsApp de la oficina y cuándo
            $table->timestamp('devolucion_avisada_at')->nullable();
            $table->foreignId('devolucion_avisada_por')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('devolucion_avisada_por');
            $table->dropColumn(['devolucion_avisada_at']);
            $table->dropIndex(['devolucion_vendedora']);
            $table->dropColumn('devolucion_vendedora');
        });
    }
};
