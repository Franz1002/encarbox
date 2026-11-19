<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los celulares (o computadoras) donde alguien activó los avisos, en "Mi cuenta" (19 de noviembre, a pedido de Franz:
 * que el celular avise cuando un cobro está por vencer o venció, cuando llega un comprobante y cuando hay un domicilio
 * nuevo para cobrar). Cada fila es la "suscripción" que da el navegador: a dónde mandarle el aviso (el servicio de
 * avisos de Google, de Mozilla o de Apple) y las claves para cifrarlo, que solo ese navegador puede leer.
 * Lo lleva App\Services\Avisos\AvisosCelular.
 *
 * La tabla nace vacía: no toca nada de lo que ya hay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suscripciones_avisos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // La dirección del servicio de avisos para ese navegador. Es larga (más de 255 letras), así que para
            // encontrarla y no repetirla se usa su huella (sha256)
            $table->text('endpoint');
            $table->char('huella', 64)->unique();
            // Las claves del navegador para cifrar el aviso (en base64url, como las da el navegador)
            $table->string('p256dh', 120);
            $table->string('auth', 40);
            // "Chrome en Android" (App\Support\Navegador), para que la persona reconozca cada equipo
            $table->string('equipo', 80)->nullable();
            // El último aviso que el servicio aceptó, y el último error si después falló
            $table->timestamp('enviado_at')->nullable();
            $table->string('error', 200)->nullable();
            $table->unsignedTinyInteger('fallos')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suscripciones_avisos');
    }
};
