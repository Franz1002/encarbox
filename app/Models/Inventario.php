<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un inventario de la oficina: toda la oficina, una fila o un casillero, quién lo hizo y, al terminar, su resumen.
 * Lo lleva App\Services\Inventario.
 */
class Inventario extends Model
{
    protected $table = 'inventarios';

    protected $fillable = ['alcance', 'valor', 'hecho_por', 'actual'];

    /**
     * Cada oficina, su inventario (V4, parte 4d): siempre se habla del de la oficina que se mira
     * (App\Services\Sucursales::deLaOficina), también fuera del panel. Mirando «Todas» con varias sucursales, ninguno:
     * la pantalla pide elegir una. Para ver todas a propósito, withoutGlobalScope(self::FILTRO_SUCURSAL).
     */
    public const FILTRO_SUCURSAL = 'sucursal';

    protected static function booted(): void
    {
        static::addGlobalScope(self::FILTRO_SUCURSAL, function (\Illuminate\Database\Eloquent\Builder $consulta): void {
            $consulta->where($consulta->getModel()->qualifyColumn('sucursal_id'), \App\Services\Sucursales::deLaOficina());
        });

        static::creating(function (self $registro): void {
            // Sin oficina elegida (el general en «Todas» con varias sucursales) no se arma ni se cuenta nada: no hay
            // forma de saber de qué mueble es
            $registro->sucursal_id ??= \App\Services\Sucursales::deLaOficina()
                ?? throw new \RuntimeException('Elige arriba la sucursal: cada una tiene su mueble y su inventario.');
        });
    }


    protected function casts(): array
    {
        return [
            'terminado_at' => 'datetime',
            'revisados' => 'array',
            'resumen' => 'array',
        ];
    }

    public function hechoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hecho_por');
    }

    public function lecturas(): HasMany
    {
        return $this->hasMany(InventarioLectura::class);
    }

    public function terminado(): bool
    {
        return $this->terminado_at !== null;
    }
}
