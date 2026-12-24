<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Un sorteo con ruleta (App\Services\Sorteos). Vale el último creado. */
class Sorteo extends Model
{
    protected $table = 'sorteos';

    protected $fillable = ['nombre', 'abierto', 'numero_completo'];

    protected $casts = ['abierto' => 'boolean', 'numero_completo' => 'boolean'];

    public function participantes(): HasMany
    {
        return $this->hasMany(SorteoParticipante::class);
    }
}
