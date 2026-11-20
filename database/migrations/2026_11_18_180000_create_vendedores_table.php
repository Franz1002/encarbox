<?php

use App\Support\Telefono;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Los vendedores (parte 5 del plan, 18 de noviembre): cada remitente, reconocido por su celular, con su enlace
 * privado (App\Models\Vendedor). Se llena con los remitentes que ya dejaron paquetes, con el nombre del más
 * nuevo; los que vengan después se anotan solos al registrar. No cambia nada de los paquetes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendedores', function (Blueprint $table) {
            $table->id();
            // Como lo guarda el paquete (+591…): así sus paquetes se encuentran por el celular
            $table->string('telefono', 20)->unique();
            $table->string('nombre');
            // Lo que va al final del enlace, encarbox.org/v/…: 20 letras y números al azar
            $table->string('enlace', 40)->unique();
            $table->timestamp('enlace_enviado_at')->nullable();
            $table->foreignId('enlace_enviado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Los que ya dejaron paquetes. Recorridos del más viejo al más nuevo: queda el nombre del último
        $vendedores = [];

        DB::table('packages')
            ->select(['id', 'remitente_nombre', 'remitente_telefono'])
            ->whereNotNull('remitente_telefono')
            ->orderBy('id')
            ->chunk(500, function ($paquetes) use (&$vendedores) {
                foreach ($paquetes as $paquete) {
                    $telefono = Telefono::normalizar($paquete->remitente_telefono);

                    if ($telefono !== null) {
                        $nombre = trim((string) $paquete->remitente_nombre);
                        $vendedores[$telefono] = $nombre !== '' ? $nombre : ($vendedores[$telefono] ?? 'Sin nombre');
                    }
                }
            });

        $ahora = now();

        foreach ($vendedores as $telefono => $nombre) {
            DB::table('vendedores')->insertOrIgnore([
                'telefono' => $telefono,
                'nombre' => mb_substr($nombre, 0, 255),
                'enlace' => Str::random(20),
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vendedores');
    }
};
