<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El contador de visitas del sitio (App\Services\VisitasSitio; lo pidió Franz el 30 de noviembre, para saber cuánta
 * gente entra a encarbox.org y de dónde llega, sobre todo desde un anuncio de TikTok). Cada fila es una página que
 * alguien vio. Sin cookies y sin datos de la persona: ni su conexión (IP) ni su navegador, solo un código que cambia
 * cada día, para no contar dos veces a la misma persona ese día.
 *
 * Tabla nueva y vacía: no cambia nada de lo que ya hay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visitas', function (Blueprint $table) {
            $table->id();
            // El día en Bolivia: el panel cuenta por día sin convertir horas
            $table->date('fecha');
            // La página, por el nombre de su ruta («inicio», «tarifas», «seguimiento.paquete»): sin el número del
            // paquete ni el enlace del vendedor
            $table->string('pagina', 40);
            // De dónde llegó (VisitasSitio::ORIGENES), o «interno»: ya estaba en el sitio
            $table->string('origen', 20);
            // Llegó por un anuncio: la marca que TikTok y Google agregan a los suyos, o utm_medium
            $table->boolean('anuncio')->default(false);
            // Con «otro»: el sitio (sin la dirección completa) o lo que dice utm_source
            $table->string('sitio', 100)->nullable();
            // celular, computadora o tableta
            $table->string('dispositivo', 12);
            // El mismo para la misma persona ese día y otro al día siguiente: no dice quién es
            $table->char('visitante', 16);
            // Al azar, uno por página abierta: si la página avisa dos veces, cuenta una
            $table->char('ficha', 16)->unique();
            $table->timestamp('created_at')->nullable();

            $table->index('fecha');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitas');
    }
};
