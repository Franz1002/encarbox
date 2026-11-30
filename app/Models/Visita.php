<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una página del sitio que alguien vio (el contador de visitas: App\Services\VisitasSitio). Sin datos de la persona:
 * la página, el día, de dónde llegó, el tipo de equipo y un código que cambia cada día. La escribe solo VisitasSitio,
 * y lo de más de un año se borra solo.
 */
class Visita extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'visitas';

    protected $fillable = [];

    protected $casts = [
        'fecha' => 'date',
        'anuncio' => 'boolean',
    ];
}
