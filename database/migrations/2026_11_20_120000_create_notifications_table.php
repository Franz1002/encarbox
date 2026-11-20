<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La campana del panel (20 de noviembre, a pedido de Franz: "una notificación tipo Facebook"): los avisos de cada
 * persona, que muestra la campana de Filament arriba, con el número de los que faltan ver. Es la tabla de siempre de
 * Laravel para las notificaciones; los avisos los crea App\Services\Avisos\AvisosPanel.
 *
 * La tabla nace vacía: no toca nada de lo que ya hay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            // De quién es el aviso (una cuenta del personal)
            $table->morphs('notifiable');
            // Lo que muestra la campana (título, texto, ícono, "Ver") y de qué es (App\Services\Avisos\AvisosPanel)
            $table->text('data');
            // Visto: lo marca la persona, o el sistema cuando alguien ya lo atendió
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
