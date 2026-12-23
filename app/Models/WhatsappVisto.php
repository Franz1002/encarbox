<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Hasta cuándo se leyó en el panel la conversación con un celular (pantalla Conversaciones).
 * Es una marca compartida por todo el personal: si alguien ya la leyó, deja de figurar como nueva.
 */
class WhatsappVisto extends Model
{
    protected $table = 'whatsapp_vistos';

    protected $primaryKey = 'telefono';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['telefono', 'visto_at', 'no_leido', 'fijado_at', 'nota'];

    protected $casts = [
        'visto_at' => 'datetime',
        'no_leido' => 'boolean',
        'fijado_at' => 'datetime',
    ];
}
