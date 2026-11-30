<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una promoción del domicilio (App\Services\Promociones): su descuento, el mensaje para ofrecerla y si está
 * encendida. Encenderla o apagarla va solo por Promociones::encender y apagar (una encendida a la vez, y queda en
 * la bitácora): por eso "activa" no se puede mandar desde un formulario.
 */
class Promocion extends Model
{
    protected $table = 'promociones';

    protected $fillable = ['nombre', 'tipo', 'valor', 'mensaje'];

    protected function casts(): array
    {
        return [
            'valor' => 'float',
            'activa' => 'boolean',
            'activada_at' => 'datetime',
        ];
    }

    public function activadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activada_por');
    }

    /** A quién se le ofreció ("Ya le escribí" en Paquetes). */
    public function ofertas(): HasMany
    {
        return $this->hasMany(PromocionOferta::class);
    }

    /** Los domicilios que se cobraron con ella. */
    public function domicilios(): HasMany
    {
        return $this->hasMany(Package::class, 'domicilio_promocion_id');
    }
}
