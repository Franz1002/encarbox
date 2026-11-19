<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los casilleros del mueble de la oficina (19 de noviembre, a pedido de Franz): filas con letras (A a G) y columnas
 * con números (1 a 13), y los "otros lugares" (PISO, MESA) para lo que no entra. Al registrar, el sistema elige uno con
 * lugar (App\Services\Casilleros). La tabla nace vacía: los casilleros los crea "Armar los casilleros", en la
 * pantalla Casilleros, el día que el mueble tenga sus etiquetas. Hasta entonces el registro sigue como siempre.
 *
 * No toca packages: el casillero de cada paquete sigue en packages.ubicacion, que es lo que dice su talón.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('casilleros', function (Blueprint $table) {
            $table->id();
            // "B4" o, en un otro lugar, su nombre ("PISO"): en mayúsculas y sin guion (Casilleros::normalizar)
            $table->string('codigo', 12)->unique();
            // casillero u otro (un otro lugar no tiene fila, columna ni límite de lugares)
            $table->string('tipo', 10)->default('casillero');
            $table->string('fila', 2)->nullable();
            $table->unsignedSmallInteger('columna')->nullable();
            // En un otro lugar, su puesto en la lista que se escribió al armar: el sistema propone el primero y los
            // demás se eligen en la lista (Franz, 19 de noviembre: lo grande va "al piso o a la mesa")
            $table->unsignedSmallInteger('orden')->nullable();
            // Cuántos paquetes chicos entran; null: los de todos (el ajuste "casilleros")
            $table->unsignedSmallInteger('lugares')->nullable();
            // false: "No usar" (roto, apartado): el registro no lo elige
            $table->boolean('activo')->default(true);
            // "Está lleno", marcado a mano: los paquetes que había adentro en ese momento (sus números), cuándo y
            // quién. Deja de valer apenas sale para siempre uno de esos paquetes
            $table->json('llena_con')->nullable();
            $table->timestamp('llena_at')->nullable();
            $table->foreignId('llena_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tipo', 'fila', 'columna']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('casilleros');
    }
};
