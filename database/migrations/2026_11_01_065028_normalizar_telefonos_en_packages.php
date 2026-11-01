<?php

use App\Support\Telefono;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('packages')->chunkById(200, function ($filas) {
            foreach ($filas as $fila) {
                DB::table('packages')->where('id', $fila->id)->update([
                    'remitente_telefono'    => Telefono::normalizar($fila->remitente_telefono) ?? $fila->remitente_telefono,
                    'destinatario_telefono' => Telefono::normalizar($fila->destinatario_telefono) ?? $fila->destinatario_telefono,
                ]);
            }
        });
    }

    public function down(): void
    {
        // No se puede revertir: el formato original no se conserva.
    }
};