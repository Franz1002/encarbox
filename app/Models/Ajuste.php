<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Ajuste extends Model
{
    protected $table = 'ajustes';

    protected $primaryKey = 'clave';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['clave', 'valor'];

    protected $casts = [
        'valor' => 'array',
    ];

    /** Lee un ajuste. Queda en caché hasta que alguien lo cambie. */
    public static function obtener(string $clave, mixed $defecto = null): mixed
    {
        $valor = Cache::rememberForever('ajuste.' . $clave, fn () => static::find($clave)?->valor);

        return $valor ?? $defecto;
    }

    /** Guarda un ajuste y limpia su caché. */
    public static function guardar(string $clave, mixed $valor): void
    {
        static::updateOrCreate(['clave' => $clave], ['valor' => $valor]);
        Cache::forget('ajuste.' . $clave);
    }
}