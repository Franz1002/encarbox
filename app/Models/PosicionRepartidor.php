<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * La última ubicación de una persona que está en ruta, una fila por persona
 * (mira App\Services\UbicacionEnVivo). "Posición" y no "ubicación" para no confundirla
 * con la columna `ubicacion` de los paquetes, que es el casillero.
 */
class PosicionRepartidor extends Model
{
    protected $table = 'posiciones_repartidor';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $fillable = [
        'user_id',
        'lat',
        'lng',
        'exactitud',
    ];

    protected $casts = [
        'lat' => 'float',
        'lng' => 'float',
        'exactitud' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
