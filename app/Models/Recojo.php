<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un recojo: ir a buscar los paquetes de un vendedor un día, con quién va (App\Services\Recojos). Sale como parada
 * en Mi ruta, en la misma ruta que las entregas. "pendiente" hasta que quien va toca "Recogido"; "cancelado" si
 * se suspende. Un vendedor tiene como mucho uno pendiente.
 *
 * Desde el 27 de noviembre también lo puede pedir el vendedor desde su enlace (App\Services\PedirRecojo): entonces
 * lleva cuándo lo pidió (pedido_at), en qué horario (franja) y cuántos paquetes son, y queda sin repartidor hasta que
 * la oficina elige quién va.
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
            // «Pedir recojo» desde el enlace del vendedor (App\Services\PedirRecojo): no van en $fillable, se guardan con forceFill
            'pedido_at' => 'datetime',
            'paquetes' => 'integer',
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
