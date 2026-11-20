<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappMensaje extends Model
{
    protected $table = 'whatsapp_mensajes';

    protected $fillable = [
        'package_id',
        'direccion',
        'telefono',
        'user_id',
        'tipo',
        'plantilla',
        'contenido',
        'wamid',
        'estado',
        'error',
        'payload',
        'cobrado',
        'categoria',
        'enviado_por',
    ];

    protected $casts = [
        'payload' => 'array',
        'cobrado' => 'boolean',
    ];

    public const ESTADOS = [
        'sent'      => 'Enviado',
        'delivered' => 'Entregado',
        'read'      => 'Leído',
        'failed'    => 'Falló',
        'recibido'  => 'Recibido',
    ];

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /** Quién lo escribió desde el panel (Conversaciones). Null en lo que envía el sistema solo. */
    public function enviadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enviado_por');
    }
}