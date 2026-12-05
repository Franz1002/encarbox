<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un recojo grande: muchos paquetes de un remitente, registrados por tandas en un mismo recibo (App\Services\RecojosGrandes). */
class RecojoGrande extends Model
{
    protected $table = 'recojos_grandes';

    protected $fillable = ['remitente_nombre', 'remitente_telefono', 'anunciados', 'creado_por'];

    protected $casts = [
        'anunciados' => 'integer',
        'terminado_at' => 'datetime',
        'comprobante_whatsapp' => 'boolean',
    ];

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function abierto(): bool
    {
        return $this->estado === 'abierto';
    }
}
