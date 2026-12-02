<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un celular que entró a un registro abierto en la PC (Registrar entre varios, App\Services\CapturaEtiquetas): una fila
 * por cuenta y registro, con la última vez que dio señales. Así la PC y los demás celulares saben quiénes están
 * ayudando. Se guarda con forceFill.
 */
class CapturaCelular extends Model
{
    protected $table = 'capturas_celulares';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'visto_at' => 'datetime',
        ];
    }

    public function conexion(): BelongsTo
    {
        return $this->belongsTo(CapturaConexion::class, 'conexion_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
