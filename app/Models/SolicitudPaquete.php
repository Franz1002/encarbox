<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lo que una vendedora pide sobre un paquete suyo (App\Services\SolicitudesPaquete, que es quien las cambia). */
class SolicitudPaquete extends Model
{
    protected $table = 'solicitudes_paquete';

    public const CELULAR = 'celular';

    public const DEVOLVER = 'devolver';

    protected $fillable = ['package_id', 'vendedor_id', 'tipo', 'celular', 'nota', 'estado', 'respuesta', 'atendida_por', 'atendida_at'];

    protected $attributes = ['estado' => 'pendiente'];

    protected $casts = ['atendida_at' => 'datetime'];

    /** De cualquier sucursal: quien la abre ya revisó que es suyo (la vendedora por su enlace, la oficina por la lista). */
    public function paquete(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id')->withoutGlobalScope(Package::FILTRO_SUCURSAL);
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class);
    }
}
