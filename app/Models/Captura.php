<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * La foto de una etiqueta que llegó desde el celular, con lo que se leyó (App\Services\CapturaEtiquetas). Su estado:
 * «leyendo» mientras se lee, «leida» o «sin_leer» al terminar, «deshecha» si el celular tocó «Deshacer» y «quitada»
 * cuando ya salió de la lista de la PC. Nada se llena desde un formulario: se guarda con forceFill.
 */
class Captura extends Model
{
    public const LEYENDO = 'leyendo';

    public const LEIDA = 'leida';

    public const SIN_LEER = 'sin_leer';

    public const DESHECHA = 'deshecha';

    public const QUITADA = 'quitada';

    protected $table = 'capturas';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'dudas' => 'array',
            'tomada_at' => 'datetime',
            'usada_at' => 'datetime',
        ];
    }

    public function conexion(): BelongsTo
    {
        return $this->belongsTo(CapturaConexion::class, 'conexion_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function paquete(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    /** ¿Ya terminó de leerse (bien o mal) y sigue en pie? Entonces puede ir a la lista de la PC. */
    public function lista(): bool
    {
        return in_array($this->estado, [self::LEIDA, self::SIN_LEER], true);
    }

    /** Lo que no se leía bien: «nombre», «celular». */
    public function dudas(): array
    {
        return array_values(array_filter((array) ($this->dudas ?? []), 'is_string'));
    }
}
