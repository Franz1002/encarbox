<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «¿Cómo le fue?» (3 de diciembre, a pedido de Franz): la calificación de 1 a 5 que deja el cliente en el seguimiento
 * de su paquete entregado, con un comentario si quiere (App\Services\Calificaciones). Solo crea la tabla, vacía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calificaciones', function (Blueprint $table) {
            $table->id();
            // Una por paquete. Si el paquete se borra, la calificación queda, con su código
            $table->foreignId('package_id')->nullable()->unique()->constrained('packages')->nullOnDelete();
            $table->string('codigo', 20);
            $table->unsignedTinyInteger('estrellas');
            $table->string('comentario', 500)->nullable();
            // Cómo se entregó: en la oficina o a domicilio, y quién lo entregó
            $table->string('entrega', 20)->nullable();
            $table->foreignId('entregado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calificaciones');
    }
};
