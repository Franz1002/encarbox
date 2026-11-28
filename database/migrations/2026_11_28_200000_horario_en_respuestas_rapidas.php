<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El horario cambió el 28 de noviembre (de lunes a viernes de 9:00 a 19:00, sábados de 9:00 a 17:00 y domingos de 9:00 a
 * 14:00). La respuesta rápida de ejemplo «Horario y dirección» tenía el de antes escrito: pasa a usar {horario}, que se
 * llena con el horario del sistema (RespuestaRapida::para), así no hay que volver a cambiarla. Solo si nadie la cambió.
 */
return new class extends Migration
{
    private const ANTES = 'Atendemos de lunes a viernes de 8:00 a 19:00 y los sábados de 7:00 a 17:00, en Calle Colombia #235, Cochabamba.';

    private const AHORA = 'Atendemos {horario}, en Calle Colombia #235, Cochabamba.';

    public function up(): void
    {
        DB::table('respuestas_rapidas')->where('texto', self::ANTES)->update(['texto' => self::AHORA, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('respuestas_rapidas')->where('texto', self::AHORA)->update(['texto' => self::ANTES, 'updated_at' => now()]);
    }
};
