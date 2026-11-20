<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La devolución del domicilio (App\Services\DevolucionDomicilio, parte 5 del plan): el cliente con la entrega
 * a domicilio ya pagada prefiere recogerlo en la oficina. Queda anotado cuánto devolverle (lo que pagó por la
 * entrega) y cuándo lo pidió; al entregarle el paquete en la oficina se le devuelve y se anota cuándo.
 * Aparte, si lo pide con el paquete ya en camino, cuándo lo pidió: para avisarle al personal y al repartidor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->decimal('devolucion_monto', 8, 2)->nullable();
            $table->timestamp('devolucion_pedida_at')->nullable();
            $table->timestamp('devolucion_at')->nullable();
            $table->timestamp('domicilio_pide_oficina_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn(['devolucion_monto', 'devolucion_pedida_at', 'devolucion_at', 'domicilio_pide_oficina_at']);
        });
    }
};
