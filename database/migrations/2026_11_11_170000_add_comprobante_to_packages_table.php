<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            // Cuándo envió el cliente su comprobante de pago por WhatsApp
            $table->dateTime('domicilio_comprobante_at')->nullable()->after('domicilio_cobro_wamid');
            // Dónde quedó guardado el archivo (dentro de storage, no en la carpeta pública)
            $table->string('domicilio_comprobante', 191)->nullable()->after('domicilio_comprobante_at');
            // El archivo en WhatsApp, por si hay que volver a bajarlo
            $table->string('domicilio_comprobante_media', 191)->nullable()->after('domicilio_comprobante');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn(['domicilio_comprobante_at', 'domicilio_comprobante', 'domicilio_comprobante_media']);
        });
    }
};
