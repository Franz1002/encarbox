<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_mensajes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_id')->nullable()->constrained()->nullOnDelete();
            $table->string('direccion', 10);            // saliente | entrante
            $table->string('telefono', 20)->index();    // 59175630825
            $table->string('user_id', 60)->nullable();  // identificador de Meta (BO.xxx)
            $table->string('tipo', 30);                 // template, text, button, location...
            $table->string('plantilla', 100)->nullable();
            $table->text('contenido')->nullable();
            $table->string('wamid', 191)->nullable()->unique();
            $table->string('estado', 20)->nullable()->index(); // sent, delivered, read, failed, recibido
            $table->text('error')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_mensajes');
    }
};