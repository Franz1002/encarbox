<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El logo de cada vendedor (2 de diciembre, a pedido de Franz): va en el ícono de la app de su página, arriba en su
 * página y en la lista de Vendedores (App\Services\LogoVendedor). Lo sube el personal o él mismo, desde su página.
 * Solo agrega columnas vacías: nadie tiene logo todavía, y sin logo todo sigue con el cubo de Encarbox.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendedores', function (Blueprint $table) {
            // La versión del logo de ahora: la carpeta donde están sus íconos (storage/app/private/vendedores/{id}/{logo})
            // y lo que cambia en su dirección, para que el celular no se quede con el de antes. Null: sin logo
            $table->string('logo', 16)->nullable();
            $table->timestamp('logo_at')->nullable();
            // Quién lo subió desde el panel. Null con logo: lo subió el vendedor desde su página
            $table->foreignId('logo_por')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vendedores', function (Blueprint $table) {
            $table->dropConstrainedForeignId('logo_por');
            $table->dropColumn(['logo', 'logo_at']);
        });
    }
};
