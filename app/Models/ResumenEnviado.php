<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un resumen del mes que el personal le envió a un vendedor por WhatsApp (App\Services\ResumenDelMes): quién y
 * cuándo, uno por vendedor y por mes ("2026-11"). Si se envía otra vez, queda la última.
 */
class ResumenEnviado extends Model
{
    protected $table = 'resumenes_enviados';

    public $timestamps = false;

    protected $fillable = ['vendedor_id', 'mes', 'enviado_at', 'enviado_por'];

    protected function casts(): array
    {
        return [
            'enviado_at' => 'datetime',
        ];
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class);
    }

    public function enviadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enviado_por');
    }
}
