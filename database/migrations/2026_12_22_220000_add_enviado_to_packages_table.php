<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «Enviado a otro lugar» (22 de diciembre, a pedido de Franz; App\Services\EnvioAOtroLugar): un paquete que se despacha
 * por una flota o una encomienda a Quillacollo o a otro departamento. El estado suma «enviado» (al final de la lista: en
 * MySQL y MariaDB no cambia lo guardado) y siete columnas vacías. Lo que ya había queda igual.
 */
return new class extends Migration
{
    private const ANTES = ['pendiente', 'entregado', 'abandonado', 'devuelto', 'en_camino'];

    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->enum('estado', [...self::ANTES, 'enviado'])->default('pendiente')->change();
            // El día en que salió: puede ser de antes, si se registra después
            $table->date('enviado_el')->nullable();
            $table->foreignId('enviado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('enviado_a', 80)->nullable();
            // Con qué flota o encomienda, y el número de su guía
            $table->string('enviado_con', 80)->nullable();
            $table->string('enviado_guia', 40)->nullable();
            // El almacenaje que se cobró al enviarlo (0: sin cobro) y cómo
            $table->decimal('enviado_cobro', 8, 2)->nullable();
            $table->string('enviado_metodo', 10)->nullable();
        });
    }

    public function down(): void
    {
        // Lo enviado ya no está en la oficina: queda como devuelto, antes de quitar el valor de la lista
        DB::table('packages')->where('estado', 'enviado')->update(['estado' => 'devuelto', 'devuelto_at' => DB::raw('fecha_entrega')]);

        Schema::table('packages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('enviado_por');
            $table->dropColumn(['enviado_el', 'enviado_a', 'enviado_con', 'enviado_guia', 'enviado_cobro', 'enviado_metodo']);
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->enum('estado', self::ANTES)->default('pendiente')->change();
        });
    }
};
