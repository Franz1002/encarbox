<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una solicitud para ser vendedor, desde encarbox.org/vendedores (App\Services\SolicitudesVendedor). Queda «pendiente»
 * hasta que el personal la aprueba (se crea el vendedor, con su enlace) o la rechaza.
 */
class SolicitudVendedor extends Model
{
    protected $table = 'solicitudes_vendedor';

    protected $fillable = ['nombre', 'tienda', 'telefono', 'que_vende', 'red_social', 'zona', 'ip'];

    // La conexión es para el personal y el registro de accesos: no viaja a la pantalla
    protected $hidden = ['ip'];

    protected function casts(): array
    {
        return ['revisada_at' => 'datetime'];
    }

    public function revisadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisada_por');
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class);
    }
}
