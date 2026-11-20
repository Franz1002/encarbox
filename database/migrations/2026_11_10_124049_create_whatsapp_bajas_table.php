<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_bajas', function (Blueprint $table) {
            $table->id();
            $table->string('telefono', 20)->unique();
            $table->foreignId('package_id')->nullable()->constrained()->nullOnDelete();
            $table->string('origen', 30)->default('boton'); // boton | manual
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_bajas');
    }
};