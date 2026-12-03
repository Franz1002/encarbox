<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un tipo de error del sistema, con cuántas veces pasó (App\Services\ErroresSistema). Lo ve solo el superusuario, en
 * Seguridad → Errores. El mensaje va sin celulares, correos ni la consulta a la base (ErroresSistema::limpiar).
 */
class ErrorSistema extends Model
{
    protected $table = 'errores_sistema';

    protected $fillable = ['huella', 'clase', 'mensaje', 'archivo', 'linea', 'donde', 'veces', 'primera_at', 'ultima_at'];

    protected $casts = [
        'primera_at' => 'datetime',
        'ultima_at' => 'datetime',
        'resuelto_at' => 'datetime',
        'veces' => 'integer',
        'linea' => 'integer',
    ];

    public function resueltoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resuelto_por');
    }

    /** El nombre corto de la clase: «QueryException», no «Illuminate\Database\QueryException». */
    public function claseCorta(): string
    {
        return class_basename($this->clase);
    }
}
