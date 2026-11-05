<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->string('lote', 20)->nullable()->index()->after('codigo');
            $table->string('destinatario_ci', 20)->nullable()->after('destinatario_telefono');
            $table->unsignedSmallInteger('bultos')->default(1)->after('descripcion');
            $table->string('estado_recepcion', 20)->default('buen_estado')->after('bultos');
            $table->boolean('fragil')->default(false)->after('estado_recepcion');
            $table->decimal('valor_declarado', 10, 2)->nullable()->after('fragil');
            $table->text('observaciones')->nullable()->after('valor_declarado');
            $table->string('metodo_pago', 10)->default('efectivo')->after('costo_almacenaje');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropIndex(['lote']);
            $table->dropColumn([
                'lote',
                'destinatario_ci',
                'bultos',
                'estado_recepcion',
                'fragil',
                'valor_declarado',
                'observaciones',
                'metodo_pago',
            ]);
        });
    }
};