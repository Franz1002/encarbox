<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un inventario de la oficina: toda la oficina, una fila o un casillero, quién lo hizo y, al terminar, su resumen.
 * Lo lleva App\Services\Inventario.
 */
class Inventario extends Model
{
    protected $table = 'inventarios';

    protected $fillable = ['alcance', 'valor', 'hecho_por', 'actual'];

    protected function casts(): array
    {
        return [
            'terminado_at' => 'datetime',
            'revisados' => 'array',
            'resumen' => 'array',
        ];
    }

    public function hechoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hecho_por');
    }

    public function lecturas(): HasMany
    {
        return $this->hasMany(InventarioLectura::class);
    }

    public function terminado(): bool
    {
        return $this->terminado_at !== null;
    }
}
