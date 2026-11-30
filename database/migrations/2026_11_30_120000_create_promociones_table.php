<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las promociones del domicilio (App\Services\Promociones; lo pidió Franz el 30 de noviembre, con el paro del
 * transporte): cada una con su descuento y su mensaje, y un interruptor para encenderla o apagarla. Encendida,
 * «Cobrar» sugiere el precio con descuento y en Paquetes aparece «Ofrecer promoción».
 *
 * Tablas nuevas y vacías, y una columna vacía en packages (con qué promoción se cobró cada domicilio): no cambia
 * ningún paquete ni ningún cobro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promociones', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 60);
            // "porcentaje" (30 % menos), "monto" (Bs 5 menos) o "precio" (un precio fijo)
            $table->string('tipo', 12);
            $table->decimal('valor', 8, 2);
            // Lo que le llega al cliente desde el WhatsApp de la oficina, con {nombre}, {paquete}, {desde} y {horario}
            $table->text('mensaje');
            // Una encendida a la vez: lo cuida App\Services\Promociones::encender
            $table->boolean('activa')->default(false);
            $table->timestamp('activada_at')->nullable();
            $table->foreignId('activada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // A quién se le ofreció cada promoción ("Ya le escribí" en «Ofrecer promoción»): una vez por paquete
        Schema::create('promocion_ofertas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('promocion_id')->constrained('promociones')->cascadeOnDelete();
            $table->foreignId('package_id')->constrained('packages')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['promocion_id', 'package_id']);
        });

        Schema::table('packages', function (Blueprint $table) {
            // La promoción con la que se cobró el domicilio: para saber si funcionó
            $table->foreignId('domicilio_promocion_id')->nullable()->constrained('promociones')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropForeign(['domicilio_promocion_id']);
            $table->dropColumn('domicilio_promocion_id');
        });

        Schema::dropIfExists('promocion_ofertas');
        Schema::dropIfExists('promociones');
    }
};
