<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El sorteo con ruleta (24 de diciembre, a pedido de Franz, para el live de TikTok; App\Services\Sorteos): cada sorteo y
 * quiénes participan. Un celular entra una sola vez por sorteo. Lo que ganó cada uno queda en su propia fila.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sorteos', function (Blueprint $table): void {
            $table->id();
            $table->string('nombre', 80);
            $table->boolean('abierto')->default(true);
            $table->boolean('numero_completo')->default(true);
            $table->timestamps();
        });

        Schema::create('sorteo_participantes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sorteo_id')->constrained('sorteos')->cascadeOnDelete();
            $table->string('telefono', 20);
            $table->string('nombre', 120);
            $table->string('premio', 60)->nullable();
            $table->timestamp('gano_at')->nullable();
            $table->timestamp('anulado_at')->nullable();
            $table->timestamp('avisado_at')->nullable();
            $table->timestamps();
            $table->unique(['sorteo_id', 'telefono']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sorteo_participantes');
        Schema::dropIfExists('sorteos');
    }
};
