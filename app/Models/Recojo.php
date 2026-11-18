<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un recojo: ir a buscar los paquetes de un vendedor un día, con quién va (App\Services\Recojos). Sale como parada
 * en Mi ruta, en la misma ruta que las entregas. "pendiente" hasta que quien va toca "Recogido"; "cancelado" si
 * se suspende. Un vendedor tiene como mucho uno pendiente.
 */
class Recojo extends Model
{
    protected $table = 'recojos';

    protected $fillable = ['vendedor_id', 'fecha', 'repartidor_id', 'nota', 'programado_por'];

    protected function casts(): array
    {
        return [
            'fecha' => 'date',
            'recogido_at' => 'datetime',
        ];
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class);
    }

    public function repartidor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'repartidor_id');
    }

    public function recogidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recogido_por');
    }
}
