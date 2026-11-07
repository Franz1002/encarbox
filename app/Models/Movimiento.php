<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class Movimiento extends Model
{
    protected $table = 'movimientos';

    public const TIPOS = [
        'registro' => 'Registro',
        'recargo' => 'Recargo',
        'domicilio' => 'Domicilio',
        'ajuste' => 'Ajuste',
    ];

    protected $fillable = [
        'fecha',
        'tipo',
        'package_id',
        'codigo',
        'lote',
        'monto',
        'metodo',
        'user_id',
        'user_nombre',
        'concepto',
        'calculado',
        'modificado',
        'nota',
    ];

    protected $casts = [
        'fecha' => 'datetime',
        'monto' => 'decimal:2',
        'calculado' => 'decimal:2',
        'modificado' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (Movimiento $movimiento) {
            $movimiento->fecha ??= now();

            // Por defecto, cobra quien tiene la sesión iniciada
            if ($movimiento->user_id === null && auth()->check()) {
                $movimiento->user_id = auth()->id();
            }

            if ($movimiento->user_nombre === null && $movimiento->user_id !== null) {
                $movimiento->user_nombre = User::whereKey($movimiento->user_id)->value('name');
            }
        });

        // El libro de caja no se modifica ni se borra: las correcciones son "ajustes"
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeEntreFechas(Builder $query, ?string $desde, ?string $hasta): Builder
    {
        return $query
            ->when($desde, fn ($q) => $q->where('fecha', '>=', Carbon::parse($desde)->startOfDay()))
            ->when($hasta, fn ($q) => $q->where('fecha', '<=', Carbon::parse($hasta)->endOfDay()));
    }
}