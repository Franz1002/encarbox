<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** «¿Cómo le fue?»: lo que calificó un cliente en el seguimiento de su paquete entregado (App\Services\Calificaciones). */
class Calificacion extends Model
{
    protected $table = 'calificaciones';

    protected $fillable = ['package_id', 'codigo', 'estrellas', 'comentario', 'entrega', 'entregado_por'];

    protected $casts = ['estrellas' => 'integer'];

    public function paquete(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function entregadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entregado_por');
    }

    /** «★★★★☆» */
    public function estrellasTexto(): string
    {
        return str_repeat('★', $this->estrellas) . str_repeat('☆', 5 - $this->estrellas);
    }
}
