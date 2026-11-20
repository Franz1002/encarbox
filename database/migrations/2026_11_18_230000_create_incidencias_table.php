<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las incidencias (parte 6 del plan; lo aprobó Franz el 18 de noviembre): un problema con un paquete (dañado,
 * perdido, entregado a otra persona…), con quién avisó, qué pasó y hasta 3 fotos (App\Services\Incidencias). Queda
 * abierta hasta que un administrador anota cómo se resolvió.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incidencias', function (Blueprint $table) {
            $table->id();
            // Si el paquete se borra, la incidencia queda: un reclamo no desaparece con el paquete. Por eso guarda
            // también su código, para saber de cuál era
            $table->foreignId('package_id')->nullable()->constrained()->nullOnDelete();
            $table->string('codigo', 30);
            // dañado, perdido, otra persona… (Incidencia::TIPOS) y quién avisó (Incidencia::AVISOS)
            $table->string('tipo', 30);
            $table->string('aviso', 20);
            $table->text('descripcion');
            // Dónde quedaron las fotos, en storage/app/private/incidencias (entran en el respaldo de cada noche)
            $table->json('fotos')->nullable();
            // abierta o resuelta
            $table->string('estado', 20)->default('abierta');
            $table->foreignId('anotada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolucion')->nullable();
            $table->timestamp('resuelta_at')->nullable();
            $table->foreignId('resuelta_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['estado', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incidencias');
    }
};
