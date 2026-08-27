<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappConversation extends Model
{
    protected $fillable = ['telefono', 'fecha_ultimo_mensaje'];

    protected $casts = [
        'fecha_ultimo_mensaje' => 'datetime',
    ];
}