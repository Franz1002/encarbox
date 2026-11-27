<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un pedido que el vendedor anotó en su enlace antes de traerlo (App\Services\PedidosVendedor): el destinatario, su
 * celular y qué es. Queda «pendiente» hasta que se registra en la oficina; entonces pasa a «registrado», unido a su
 * paquete.
 */
class PedidoVendedor extends Model
{
    protected $table = 'pedidos_vendedor';

    protected $fillable = ['destinatario_nombre', 'destinatario_telefono', 'descripcion'];

    protected function casts(): array
    {
        return ['registrado_at' => 'datetime'];
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class);
    }

    public function paquete(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }
}
