<?php

namespace App\Models;

use App\Services\Sucursales;
use Illuminate\Database\Eloquent\Model;

/**
 * Una oficina de Encarbox (V4, desde el 21 de diciembre): su dirección, su ubicación, sus celulares y su horario. La
 * principal (Cochabamba) es la que hoy usa todo el sistema (App\Services\Sucursales::aplicarAConfig). Se cambian en
 * Administración → Sucursales.
 */
class Sucursal extends Model
{
    protected $table = 'sucursales';

    protected $fillable = [
        'nombre', 'ciudad', 'departamento', 'direccion', 'direccion_ticket', 'direccion_corta',
        'lat', 'lng', 'whatsapp', 'telefonos', 'horarios', 'activa',
    ];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
            'telefonos' => 'array',
            'horarios' => 'array',
            'principal' => 'boolean',
            'activa' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Lo que se cambia en el panel se ve al momento en este pedido; los demás lo leen al arrancar
        static::saved(fn () => Sucursales::olvidar());

        // Una sucursal nueva empieza con el mismo mueble de casilleros que la principal (V4, 4d)
        static::created(fn (Sucursal $sucursal) => $sucursal->principal ? null : Sucursales::copiarMueble((int) $sucursal->getKey()));
    }
}
