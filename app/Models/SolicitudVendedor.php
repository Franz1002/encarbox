<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una solicitud para ser vendedor, desde encarbox.org/vendedores (App\Services\SolicitudesVendedor). Queda «pendiente»
 * hasta que el personal la aprueba (se crea el vendedor, con su enlace) o la rechaza. «en_espera» es de quien dejó sus
 * datos para cuando abra una sucursal (App\Services\ProximaSucursal).
 */
class SolicitudVendedor extends Model
{
    protected $table = 'solicitudes_vendedor';

    protected $fillable = ['nombre', 'tienda', 'telefono', 'que_vende', 'red_social', 'zona', 'sucursal_id', 'ip'];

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

    /** La que espera, si dejó sus datos para cuando abra. */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class);
    }
}
