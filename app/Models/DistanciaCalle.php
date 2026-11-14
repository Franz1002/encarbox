<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una distancia por calle desde la oficina hasta un punto, ya calculada (mira App\Services\RutaPorCalle).
 */
class DistanciaCalle extends Model
{
    protected $table = 'distancias_calle';

    protected $fillable = ['desde', 'lat', 'lng', 'metros', 'segundos'];

    protected $casts = [
        'lat' => 'float',
        'lng' => 'float',
        'metros' => 'integer',
        'segundos' => 'integer',
    ];
}
