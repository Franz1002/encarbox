<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Que a un paquete se le ofreció una promoción ("Ya le escribí" en «Ofrecer promoción»): quién y cuándo. */
class PromocionOferta extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'promocion_ofertas';

    protected $fillable = ['promocion_id', 'package_id', 'user_id'];

    public function promocion(): BelongsTo
    {
        return $this->belongsTo(Promocion::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
