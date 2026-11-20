<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El celular de cada persona del equipo (plan de seguridad del 17 de noviembre de 2026: "cada usuario debe
 * tener su propio número"). En E.164 (+591…), como en los paquetes, y sin repetir. El cliente verá en el
 * seguimiento de su paquete el de quien se lo lleva. La migración no le pone número a nadie: se carga en Usuarios.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('celular', 20)->nullable()->unique()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['celular']);
            $table->dropColumn('celular');
        });
    }
};
