<?php

namespace App\Models;

use App\Services\Sorteos;
use App\Support\Telefono;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un cliente que participa en un sorteo (App\Services\Sorteos) y, si ganó, su premio. */
class SorteoParticipante extends Model
{
    protected $table = 'sorteo_participantes';

    protected $fillable = ['sorteo_id', 'telefono', 'nombre', 'es_cliente', 'premio', 'sin_canaston', 'gano_at', 'anulado_at', 'avisado_at'];

    protected $casts = ['es_cliente' => 'boolean', 'sin_canaston' => 'boolean', 'gano_at' => 'datetime', 'anulado_at' => 'datetime', 'avisado_at' => 'datetime'];

    public function sorteo(): BelongsTo
    {
        return $this->belongsTo(Sorteo::class);
    }

    /** Los que siguen en la ruleta: todavía no les tocó. */
    public function scopeEnJuego(Builder $consulta): Builder
    {
        return $consulta->whereNull('gano_at');
    }

    /** Por el canastón van todos, también los que ya ganaron un vaso; menos a quien se le anuló su premio. */
    public function scopeParaCanaston(Builder $consulta): Builder
    {
        return $consulta->whereNull('anulado_at')->where('sin_canaston', false);
    }

    public function ganoCanaston(): bool
    {
        return str_ends_with((string) $this->premio, Sorteos::CANASTON_TEXTO);
    }

    /** El celular como sale en la pantalla del live: entero o con los últimos 4. */
    public function celular(bool $completo): string
    {
        return $completo ? Telefono::corto($this->telefono) : '•••• ' . substr($this->telefono, -4);
    }
}
