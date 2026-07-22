<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Barryvdh\DomPDF\Facade\Pdf;

class Package extends Model
{
    protected $fillable = [
        'codigo',
        'remitente_nombre',
        'remitente_telefono',
        'destinatario_nombre',
        'destinatario_telefono',
        'descripcion',
        'ubicacion',
        'costo_almacenaje',
        'estado',
        'registrado_por',
        'entregado_por',
        'fecha_entrega',
    ];

    protected $casts = [
        'costo_almacenaje' => 'decimal:2',
        'fecha_entrega' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($package) {
            if (empty($package->codigo)) {
                $package->codigo = self::generarCodigo();
            }
        });
    }

    public static function generarCodigo(): string
    {
        // Excluye 0, O, 1, I para evitar confusiones al leer/escribir a mano
        $caracteres = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $codigo = 'ENB-' . collect(range(1, 6))
                ->map(fn() => $caracteres[random_int(0, strlen($caracteres) - 1)])
                ->implode('');
        } while (self::where('codigo', $codigo)->exists());

        return $codigo;
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function entregadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entregado_por');
    }

    public function generarTicketPdf()
    {
        return Pdf::loadView('pdf.ticket', ['package' => $this])
            ->setPaper([0, 0, 320, 500]); // ancho angosto tipo comprobante, alto flexible
    }
}
