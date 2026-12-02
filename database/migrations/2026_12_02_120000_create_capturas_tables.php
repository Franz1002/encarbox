<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registrar con la cámara del celular (App\Services\CapturaEtiquetas, 2 de diciembre, a pedido de Franz). Crea dos
 * tablas vacías: no toca los paquetes.
 *
 * - capturas_conexiones: un registro abierto en la PC con su QR. El celular que lo escanea le manda fotos.
 * - capturas: cada foto de una etiqueta, con lo que se leyó. La foto se borra al registrar el recibo, o al día
 *   siguiente si no se registra (lo eligió Franz: "solo mientras se registra").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('capturas_conexiones', function (Blueprint $table) {
            $table->id();
            // Va en el QR: con él (y una cuenta que registra) el celular entra a este registro
            $table->string('token', 64)->unique();
            // Quien tiene el registro abierto en la PC
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // La última vez que la PC preguntó, y que el celular mandó algo (y con qué cuenta)
            $table->timestamp('pc_visto_at')->nullable();
            $table->timestamp('celular_visto_at')->nullable();
            $table->foreignId('celular_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cerrada_at')->nullable();
            $table->timestamps();
        });

        Schema::create('capturas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conexion_id')->constrained('capturas_conexiones')->cascadeOnDelete();
            // Quien la tomó con el celular
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // En el disco local (storage/app/private/capturas): fuera de git, de la carpeta pública y del respaldo
            $table->string('foto')->nullable();
            // leyendo, leida, sin_leer, deshecha (la deshizo el celular) o quitada (ya salió de la lista de la PC)
            $table->string('estado', 20)->default('leyendo');
            $table->string('nombre', 120)->nullable();
            $table->string('celular', 30)->nullable();
            // Lo que no se leía bien: ["nombre", "celular"]
            $table->json('dudas')->nullable();
            // Por qué no se leyó, en palabras del personal
            $table->string('motivo', 200)->nullable();
            // Con qué se leyó («ocrspace-3»): cuenta las lecturas de cada día, que gastan del cupo gratis
            $table->string('leida_con', 60)->nullable();
            // La PC la puso en su lista, y se registró
            $table->timestamp('tomada_at')->nullable();
            $table->timestamp('usada_at')->nullable();
            $table->foreignId('package_id')->nullable()->constrained('packages')->nullOnDelete();
            $table->timestamps();

            $table->index(['conexion_id', 'estado']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('capturas');
        Schema::dropIfExists('capturas_conexiones');
    }
};
