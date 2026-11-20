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

    /** Alguien lo quitó en la página "Impresora" (quitada_por): ya no va a salir. Se borra a los 2 días. */
    public const QUITADA = 'quitada';

    /** Los que no salieron: la página "Impresora" los muestra con "Volver a imprimir" y "Quitar". */
    public const NO_SALIERON = [self::FALLIDA, self::VENCIDA];

    protected $fillable = [
        'descripcion',
        'datos',
        'estado',
        'sin_vencer',
        'intentos',
        'error',
        'user_id',
        'impresa_at',
        'otra_vez_at',
        'otra_vez_por',
        'quitada_por',
    ];

    protected $casts = [
        'intentos' => 'integer',
        'sin_vencer' => 'boolean',
        'impresa_at' => 'datetime',
        'otra_vez_at' => 'datetime',
    ];

    /** Quién lo pidió. */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Quién lo volvió a imprimir (en la página "Impresora"). */
    public function otraVezPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'otra_vez_por');
    }

    /** Quién lo quitó. */
    public function quitadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'quitada_por');
    }
}
