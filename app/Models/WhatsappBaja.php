<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappBaja extends Model
{
    protected $table = 'whatsapp_bajas';

    protected $fillable = ['telefono', 'package_id', 'origen'];

    /** Guarda el número solo con dígitos: 59175630825 */
    public static function normalizar(?string $telefono): string
    {
        return preg_replace('/\D/', '', (string) $telefono);
    }

    public static function estaDeBaja(?string $telefono): bool
    {
        $numero = self::normalizar($telefono);

        return $numero !== '' && self::where('telefono', $numero)->exists();
    }
}