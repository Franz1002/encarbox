<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un celular donde un vendedor activó los avisos de su página: a dónde mandarle cada aviso, las claves para cifrarlo y
 * qué avisos eligió recibir. Lo lleva App\Services\Avisos\AvisosVendedor.
 *
 * La dirección y las claves no viajan a ninguna pantalla ni a ningún JSON ($hidden): con ellas (y la clave del
 * sistema) se le pueden mandar avisos a ese celular.
 */
class SuscripcionVendedor extends Model
{
    protected $table = 'suscripciones_vendedor';

    protected $fillable = ['vendedor_id', 'endpoint', 'huella', 'p256dh', 'auth', 'equipo', 'tipos'];

    protected $hidden = ['endpoint', 'huella', 'p256dh', 'auth'];

    protected $casts = [
        'tipos' => 'array',
        'enviado_at' => 'datetime',
        'fallos' => 'integer',
    ];

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class);
    }

    /** ¿Quiere este aviso en este celular? Sin elegir (null), todos. */
    public function quiere(string $tipo): bool
    {
        return $this->tipos === null || in_array($tipo, $this->tipos, true);
    }
}
