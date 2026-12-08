<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedidos de la tienda en línea (8 de diciembre, etapa 3 de la tienda): al confirmar un pedido allá, llega aquí como un
 * pedido por traer de la tienda (App\Services\PedidosTienda). Su número de la tienda («T-0001») lo identifica: si la
 * tienda lo manda dos veces, no se anota dos veces. Solo suma una columna vacía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos_vendedor', function (Blueprint $table) {
            $table->string('tienda_pedido', 20)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('pedidos_vendedor', function (Blueprint $table) {
            $table->dropUnique(['tienda_pedido']);
            $table->dropColumn('tienda_pedido');
        });
    }
};
