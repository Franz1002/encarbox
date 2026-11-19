<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un celular (o una computadora) con los avisos activados en "Mi cuenta": a dónde mandarle cada aviso y las
 * claves para cifrarlo. Lo lleva App\Services\Avisos\AvisosCelular.
 *
 * La dirección y las claves no viajan a ninguna pantalla ni a ningún JSON ($hidden): con ellas (y la clave del
 * sistema) se le pueden mandar avisos a ese equipo.
 */
class SuscripcionAvisos extends Model
{
    protected $table = 'suscripciones_avisos';

    protected $fillable = ['user_id', 'endpoint', 'huella', 'p256dh', 'auth', 'equipo'];

    protected $hidden = ['endpoint', 'huella', 'p256dh', 'auth'];

    protected $casts = [
        'enviado_at' => 'datetime',
        'fallos' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** La huella de una dirección: así se busca, porque la dirección es demasiado larga para un índice. */
    public static function huellaDe(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }
}
