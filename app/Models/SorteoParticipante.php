<?php

namespace App\Models;

use App\Support\Telefono;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un cliente que participa en un sorteo (App\Services\Sorteos) y, si ganó, su premio. */
class SorteoParticipante extends Model
{
    protected $table = 'sorteo_participantes';

    protected $fillable = ['sorteo_id', 'telefono', 'nombre', 'es_cliente', 'premio', 'gano_at', 'anulado_at', 'avisado_at'];

    protected $casts = ['es_cliente' => 'boolean', 'gano_at' => 'datetime', 'anulado_at' => 'datetime', 'avisado_at' => 'datetime'];

    public function sorteo(): BelongsTo
    {
        return $this->belongsTo(Sorteo::class);
    }

    /** Los que siguen en la ruleta: todavía no les tocó. */
    public function scopeEnJuego(Builder $consulta): Builder
    {
        return $consulta->whereNull('gano_at');
    }

    /** El celular como sale en la pantalla del live: entero o con los últimos 4. */
    public function celular(bool $completo): string
    {
        return $completo ? Telefono::corto($this->telefono) : '•••• ' . substr($this->telefono, -4);
    }
}
