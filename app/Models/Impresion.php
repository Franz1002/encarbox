<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un ticket en espera de salir por la térmica de la oficina (mira App\Services\ColaImpresion).
 */
class Impresion extends Model
{
    protected $table = 'impresiones';

    public const PENDIENTE = 'pendiente';

    public const IMPRESA = 'impresa';

    /** No se pudo imprimir después de varios intentos. */
    public const FALLIDA = 'fallida';

    /** Esperó demasiado: ya no sale sola. Lo que lleva talones espera mucho más (mira ColaImpresion). */
    public const VENCIDA = 'vencida';

    protected $fillable = [
        'descripcion',
        'datos',
        'estado',
        'sin_vencer',
        'intentos',
        'error',
        'user_id',
        'impresa_at',
    ];

    protected $casts = [
        'intentos' => 'integer',
        'sin_vencer' => 'boolean',
        'impresa_at' => 'datetime',
    ];

    /** Quién lo pidió (o quién lo volvió a imprimir). */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
