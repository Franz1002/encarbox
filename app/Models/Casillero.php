<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un casillero del mueble de la oficina ("B4": fila B, columna 4) o un "otro lugar" (PISO, MESA), adonde va lo que
 * no entra en ninguno: el sistema propone el primero de la lista (orden). Lo que tiene adentro no se guarda aquí: son los paquetes que esperan con ese casillero en
 * packages.ubicacion, y los cuenta App\Services\Casilleros cada vez. Así entregar un paquete libera su lugar sin
 * que nadie anote nada.
 */
class Casillero extends Model
{
    protected $table = 'casilleros';

    public const CASILLERO = 'casillero';

    /** Un "otro lugar", como PISO: sin fila, sin columna y sin límite. */
    public const OTRO = 'otro';

    protected $fillable = ['codigo', 'tipo', 'fila', 'columna', 'orden', 'lugares', 'activo'];

    /**
     * Cada oficina, su mueble (V4, parte 4d): siempre se habla del de la oficina que se mira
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
            'columna' => 'integer',
            'orden' => 'integer',
            'lugares' => 'integer',
            'activo' => 'boolean',
            'llena_con' => 'array',
            'llena_at' => 'datetime',
        ];
    }

    /** Quién lo marcó lleno a mano. */
    public function marcadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'llena_por');
    }

    public function esOtroLugar(): bool
    {
        return $this->tipo === self::OTRO;
    }
}
