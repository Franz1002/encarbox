<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los celulares donde un vendedor activó los avisos en su página (27 de noviembre, a pedido de Franz): que su celular
 * le avise cuando recibimos sus paquetes, cuando se entrega uno, cuando no encontramos al destinatario y cuando la
 * oficina confirma su recojo. Como suscripciones_avisos (los del personal), pero de un vendedor y con lo que él eligió
 * recibir (tipos). Lo lleva App\Services\Avisos\AvisosVendedor.
 *
 * La tabla nace vacía: no toca nada de lo que ya hay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suscripciones_vendedor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendedor_id')->constrained('vendedores')->cascadeOnDelete();
            // La dirección del servicio de avisos para ese navegador. Es larga, así que se busca por su huella (sha256)
            $table->text('endpoint');
            $table->char('huella', 64)->unique();
            // Las claves del navegador para cifrar el aviso (en base64url, como las da el navegador)
            $table->string('p256dh', 120);
            $table->string('auth', 40);
            // "Chrome en Android" (App\Support\Navegador)
            $table->string('equipo', 80)->nullable();
            // Qué avisos quiere en este celular (AvisosVendedor::TIPOS): null, todos
            $table->json('tipos')->nullable();
            // El último aviso que el servicio aceptó, y el último error si después falló
            $table->timestamp('enviado_at')->nullable();
            $table->string('error', 200)->nullable();
            $table->unsignedTinyInteger('fallos')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suscripciones_vendedor');
    }
};
