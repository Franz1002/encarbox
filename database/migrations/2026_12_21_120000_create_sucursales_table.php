<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Las sucursales (V4, 21 de diciembre, a pedido de Franz: Quillacollo y, más adelante, otros departamentos). Desde aquí
 * salen la dirección, la ubicación, los celulares y el horario de cada oficina (App\Services\Sucursales), que antes
 * estaban escritos en config/encarbox.php.
 *
 * Crea Cochabamba con los datos que tenía config ese día, como la principal: por fuera no cambia nada. Y Quillacollo,
 * no activa y sin dirección, para que Franz la complete en el panel cuando tenga sus datos. No toca ninguna otra tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sucursales', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 60);
            $table->string('ciudad', 60);
            $table->string('departamento', 60);
            // La dirección en una frase (el sitio, WhatsApp), la del encabezado del ticket y la corta (va con el celular)
            $table->string('direccion', 160)->nullable();
            $table->string('direccion_ticket', 60)->nullable();
            $table->string('direccion_corta', 40)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            // El WhatsApp de la oficina (el que atiende una persona) y los celulares para consultas: 8 cifras, sin el 591
            $table->string('whatsapp', 20)->nullable();
            $table->json('telefonos')->nullable();
            // Los tramos del horario: [{"semana": ["Monday", …], "abre": "09:00", "cierra": "19:00"}]
            $table->json('horarios')->nullable();
            $table->boolean('principal')->default(false);
            $table->boolean('activa')->default(false);
            $table->timestamps();
        });

        $ahora = now();
        $lunesAViernes = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

        DB::table('sucursales')->insert([
            [
                'nombre' => 'Cochabamba',
                'ciudad' => 'Cochabamba',
                'departamento' => 'Cochabamba',
                'direccion' => 'Calle Colombia #235, entre calles Baptista y España',
                'direccion_ticket' => 'Calle Colombia #235 (Baptista y España)',
                'direccion_corta' => 'Calle Colombia #235',
                'lat' => -17.391183,
                'lng' => -66.157566,
                'whatsapp' => '62208746',
                'telefonos' => json_encode(['62208746', '67547583']),
                'horarios' => json_encode([
                    ['semana' => $lunesAViernes, 'abre' => '09:00', 'cierra' => '19:00'],
                    ['semana' => ['Saturday'], 'abre' => '09:00', 'cierra' => '17:00'],
                    ['semana' => ['Sunday'], 'abre' => '09:00', 'cierra' => '14:00'],
                ]),
                'principal' => true,
                'activa' => true,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ],
            [
                // Sin domingo: desde enero de 2027 ninguna sucursal atiende los domingos (Franz, 21 de diciembre)
                'nombre' => 'Quillacollo',
                'ciudad' => 'Quillacollo',
                'departamento' => 'Cochabamba',
                'direccion' => null,
                'direccion_ticket' => null,
                'direccion_corta' => null,
                'lat' => null,
                'lng' => null,
                'whatsapp' => null,
                'telefonos' => json_encode([]),
                'horarios' => json_encode([
                    ['semana' => $lunesAViernes, 'abre' => '09:00', 'cierra' => '19:00'],
                    ['semana' => ['Saturday'], 'abre' => '09:00', 'cierra' => '17:00'],
                ]),
                'principal' => false,
                'activa' => false,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('sucursales');
    }
};
