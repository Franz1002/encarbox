<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Conversaciones como WhatsApp (28 de noviembre, a pedido de Franz):
 *
 * - En cada mensaje, el archivo que trae (una foto, un audio, un documento), guardado privado en el sistema: dónde,
 *   de qué tipo, su nombre y cuánto pesa. Los que mandan los clientes se borran solos a los 90 días. Y el nombre que el
 *   cliente tiene en su WhatsApp («perfil»), que Meta manda con cada mensaje.
 * - Las respuestas rápidas, que crea y cambia un administrador. Vienen 5 de ejemplo.
 *
 * Las columnas nacen vacías y la tabla nueva solo con los ejemplos: no cambia ningún mensaje.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            $table->string('media_ruta')->nullable();
            $table->string('media_mime', 100)->nullable();
            $table->string('media_nombre')->nullable();
            $table->unsignedInteger('media_bytes')->nullable();
            $table->string('perfil', 100)->nullable();
        });

        Schema::create('respuestas_rapidas', function (Blueprint $table) {
            $table->id();
            $table->string('titulo', 40);
            $table->text('texto');
            $table->unsignedSmallInteger('orden')->default(0);
            $table->timestamps();
        });

        $ahora = now();
        $ejemplos = [
            ['Ya está en camino', 'Hola, {nombre}. Su paquete ya salió con nuestro repartidor y llega hoy. Puede ver por dónde va en el enlace que le enviamos.'],
            ['Horario y dirección', 'Atendemos de lunes a viernes de 8:00 a 19:00 y los sábados de 7:00 a 17:00, en Calle Colombia #235, Cochabamba.'],
            ['Gracias por su pago', '¡Gracias por su pago, {nombre}! Ya lo confirmamos.'],
            ['Número de paquete', 'Su número de paquete es {paquete}. Para recogerlo, díganos ese número y su celular.'],
            ['Lo estamos revisando', 'Gracias por escribirnos. Lo estamos revisando y le respondemos en unos minutos.'],
        ];

        foreach ($ejemplos as $i => [$titulo, $texto]) {
            DB::table('respuestas_rapidas')->insert([
                'titulo' => $titulo, 'texto' => $texto, 'orden' => $i + 1, 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('respuestas_rapidas');

        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            $table->dropColumn(['media_ruta', 'media_mime', 'media_nombre', 'media_bytes', 'perfil']);
        });
    }
};
