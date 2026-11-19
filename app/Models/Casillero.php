<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un casillero del mueble de la oficina ("B4": fila B, columna 4) o un "otro lugar" (PISO, MESA), adonde va lo que
 * no entra en ninguno: el sistema propone el primero de la lista (orden). Lo que tiene adentro no se guarda aquí: son los paquetes que esperan con ese casillero en
 * packages.ubicacion, y los cuenta App\Services\Casilleros cada vez. Así entregar un paquete libera su lugar sin
 * que nadie anote nada.
 */
class Casillero extends Model
{
    protected $table = 'casilleros';

    public const CASILLERO = 'casillero';

    /** Un "otro lugar", como PISO: sin fila, sin columna y sin límite. */
    public const OTRO = 'otro';

    protected $fillable = ['codigo', 'tipo', 'fila', 'columna', 'orden', 'lugares', 'activo'];

    protected function casts(): array
    {
        return [
            'columna' => 'integer',
            'orden' => 'integer',
            'lugares' => 'integer',
            'activo' => 'boolean',
            'llena_con' => 'array',
            'llena_at' => 'datetime',
        ];
    }

    /** Quién lo marcó lleno a mano. */
    public function marcadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'llena_por');
    }

    public function esOtroLugar(): bool
    {
        return $this->tipo === self::OTRO;
    }
}
