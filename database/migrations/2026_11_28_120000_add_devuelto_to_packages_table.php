<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Devolver al remitente» (App\Services\DevolucionRemitente; lo pidió Franz el 28 de noviembre): un paquete que el
 * comprador canceló vuelve a quien lo envió. El estado suma «devuelto» (al final de la lista: en MySQL y MariaDB eso
 * no reescribe la tabla) y quedan cuándo, quién, por qué y lo que se cobró, si se cobró. No cambia ningún paquete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->enum('estado', ['pendiente', 'entregado', 'abandonado', 'devuelto'])->default('pendiente')->change();
            $table->timestamp('devuelto_at')->nullable();
            // Las cuentas no se borran, se desactivan. Si alguna vez se borrara una, queda la fecha sin el nombre
            $table->foreignId('devuelto_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('devuelto_motivo', 160)->nullable();
            // Lo que pagó el remitente por el almacenaje al devolvérselo (0: sin cobro) y cómo
            $table->decimal('devuelto_cobro', 8, 2)->nullable();
            $table->string('devuelto_metodo', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropForeign(['devuelto_por']);
            $table->dropColumn(['devuelto_at', 'devuelto_por', 'devuelto_motivo', 'devuelto_cobro', 'devuelto_metodo']);
        });

        // Lo devuelto vuelve a «entregado» antes de quitar el valor de la lista
        \Illuminate\Support\Facades\DB::table('packages')->where('estado', 'devuelto')->update(['estado' => 'entregado']);

        Schema::table('packages', function (Blueprint $table) {
            $table->enum('estado', ['pendiente', 'entregado', 'abandonado'])->default('pendiente')->change();
        });
    }
};
