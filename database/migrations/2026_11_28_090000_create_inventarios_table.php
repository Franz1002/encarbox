<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El inventario de la oficina (28 de noviembre, a pedido de Franz): se escanean los talones de lo que hay en los
 * casilleros y el sistema dice qué falta, qué está en otro casillero y qué no debería estar ahí. Lo lleva
 * App\Services\Inventario.
 *
 * - inventarios: cada inventario, de toda la oficina, una fila o un casillero, quién lo hizo, cuándo, el casillero
 *   donde está ahora y los que ya revisó, y al terminar su resumen (lo que faltó, lo que no se revisó), guardado tal
 *   como estaba ese día: lo que se espera en un casillero cambia con cada paquete que entra o sale.
 * - inventario_lecturas: cada talón escaneado, en qué casillero estaba y qué se vio en ese momento (bien, en otro
 *   casillero o para revisar). Uno por paquete en cada inventario; un talón que no es de ningún paquete, una vez.
 *
 * Las tablas nacen vacías: no tocan nada de lo que ya hay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventarios', function (Blueprint $table) {
            $table->id();
            // todo, fila o casillero; y cuál (la letra de la fila, el código del casillero)
            $table->string('alcance', 20);
            $table->string('valor', 20)->nullable();
            $table->foreignId('hecho_por')->constrained('users');
            // El casillero donde está ahora y los que ya dio por revisados («Listo con B4»)
            $table->string('actual', 20)->nullable();
            $table->json('revisados')->nullable();
            $table->timestamp('terminado_at')->nullable();
            $table->json('resumen')->nullable();
            $table->timestamps();

            $table->index('terminado_at');
        });

        Schema::create('inventario_lecturas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventario_id')->constrained('inventarios')->cascadeOnDelete();
            $table->foreignId('package_id')->nullable()->constrained('packages')->nullOnDelete();
            // Lo leído, como queda escrito: «REF-1024» o «ENB-K3A7UV»
            $table->string('texto', 30);
            // Dónde estaba al escanearlo (null: «toda la oficina», sin el mueble armado)
            $table->string('casillero', 20)->nullable();
            // ok (en su casillero), otro (en otro casillero) o revisar (entregado, en ruta, sin paquete…)
            $table->string('resultado', 10);
            // El casillero que decía el sistema al escanearlo, y por qué hay que revisarlo
            $table->string('decia', 60)->nullable();
            $table->string('nota', 255)->nullable();
            // Cuándo se pasó a ese casillero con «Pasar a …»
            $table->timestamp('corregido_at')->nullable();
            $table->timestamps();

            $table->unique(['inventario_id', 'package_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventario_lecturas');
        Schema::dropIfExists('inventarios');
    }
};
