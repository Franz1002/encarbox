<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un paquete escaneado en un inventario, y en qué casillero estaba. */
class InventarioLectura extends Model
{
    protected $table = 'inventario_lecturas';

    protected $fillable = ['inventario_id', 'package_id', 'texto', 'casillero', 'resultado', 'decia', 'nota'];

    protected function casts(): array
    {
        return [
            'corregido_at' => 'datetime',
        ];
    }

    public function inventario(): BelongsTo
    {
        return $this->belongsTo(Inventario::class);
    }

    public function paquete(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }
}
