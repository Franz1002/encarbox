<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El domicilio de los pedidos de la tienda en línea (9 de diciembre, etapa 3 de la tienda, parte 3): el cliente ya eligió
 * «A domicilio» y escribió su dirección al comprar. Con esto su aviso le pide la ubicación de una vez y no se le vuelve a
 * pedir la referencia (App\Services\PedidosTienda). Solo suma dos columnas vacías.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos_vendedor', function (Blueprint $table) {
            // «domicilio» u «oficina»; vacío en los pedidos de los vendedores y en los de la tienda de antes
            $table->string('tienda_entrega', 10)->nullable();
            // La zona, la dirección y la referencia que escribió el cliente en la tienda
            $table->string('tienda_direccion', 300)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pedidos_vendedor', function (Blueprint $table) {
            $table->dropColumn(['tienda_entrega', 'tienda_direccion']);
        });
    }
};
