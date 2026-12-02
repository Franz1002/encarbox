<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un registro abierto en la PC al que uno o varios celulares le mandan paquetes, con una foto de la etiqueta o escritos
 * a mano (App\Services\CapturaEtiquetas). Lo abre «Capturar con celulares», en Registrar paquete; su token va en el QR
 * y en «Ayudar a registrar». La PC cuenta aquí su remitente y cuántos paquetes tiene su lista, para que los celulares lo
 * vean. Nada de esto se llena desde un formulario: se guarda con forceFill.
 */
class CapturaConexion extends Model
{
    protected $table = 'capturas_conexiones';

    protected $fillable = [];

    // El token es la llave del QR: no viaja a ningún JSON
    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'pc_visto_at' => 'datetime',
            'celular_visto_at' => 'datetime',
            'cerrada_at' => 'datetime',
        ];
    }

    /** Quien tiene el registro abierto en la PC. */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** La última cuenta que mandó una foto desde un celular. */
    public function celularDe(): BelongsTo
    {
        return $this->belongsTo(User::class, 'celular_por');
    }

    public function capturas(): HasMany
    {
        return $this->hasMany(Captura::class, 'conexion_id');
    }

    /** Los celulares que entraron a este registro (Registrar entre varios), con la última vez que dieron señales. */
    public function celulares(): HasMany
    {
        return $this->hasMany(CapturaCelular::class, 'conexion_id');
    }
}
