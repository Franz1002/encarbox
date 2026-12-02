<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registrar entre varios (App\Services\CapturaEtiquetas, 2 de diciembre, a pedido de Franz): con 50 paquetes de una
 * vendedora, dos o tres personas cargan desde su celular, con una foto o escribiendo, al mismo registro de la PC, y ahí
 * una sola persona revisa y registra: un solo recibo. Solo agrega: una tabla vacía y columnas vacías.
 *
 * - capturas_celulares: cada celular que entró a un registro, con su cuenta y cuándo dio señales por última vez.
 * - capturas_conexiones: lo que cuenta la PC cada vez que pregunta, para que los celulares lo vean («Recibo de Tienda
 *   Sol: 32 paquetes»): el remitente que escribió, cuántos paquetes tiene su lista y cuántos de esos escribió ella.
 * - capturas: lo escrito a mano en el celular (sin foto), qué es y el tamaño elegido (la tarifa).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('capturas_celulares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conexion_id')->constrained('capturas_conexiones')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('visto_at')->nullable();
            $table->timestamps();

            $table->unique(['conexion_id', 'user_id']);
        });

        Schema::table('capturas_conexiones', function (Blueprint $table) {
            $table->string('remitente', 120)->nullable()->after('user_id');
            $table->unsignedSmallInteger('en_lista')->nullable()->after('remitente');
            $table->unsignedSmallInteger('en_pc')->nullable()->after('en_lista');
        });

        Schema::table('capturas', function (Blueprint $table) {
            $table->boolean('a_mano')->default(false)->after('foto');
            $table->string('descripcion', 200)->nullable()->after('celular');
            $table->decimal('tarifa', 8, 2)->nullable()->after('descripcion');
        });
    }

    public function down(): void
    {
        Schema::table('capturas', function (Blueprint $table) {
            $table->dropColumn(['a_mano', 'descripcion', 'tarifa']);
        });

        Schema::table('capturas_conexiones', function (Blueprint $table) {
            $table->dropColumn(['remitente', 'en_lista', 'en_pc']);
        });

        Schema::dropIfExists('capturas_celulares');
    }
};
