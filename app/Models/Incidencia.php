<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una incidencia: un problema con un paquete, con quién avisó, qué pasó y hasta 3 fotos (App\Services\Incidencias).
 * "abierta" hasta que un administrador escribe cómo se resolvió; entonces "resuelta". Si el paquete se borra, la
 * incidencia queda con su código.
 */
class Incidencia extends Model
{
    protected $table = 'incidencias';

    /** Los problemas que se pueden anotar, como los aprobó Franz el 18 de noviembre. */
    public const TIPOS = [
        'danado' => 'Dañado',
        'perdido' => 'Perdido',
        'otra_persona' => 'Entregado a otra persona',
        'faltante' => 'Le falta algo o llegó abierto',
        'demora' => 'Demora',
        'cobro' => 'Cobro equivocado',
        'otro' => 'Otro',
    ];

    /** Quién avisó del problema. */
    public const AVISOS = [
        'destinatario' => 'Destinatario',
        'remitente' => 'Remitente',
        'personal' => 'Personal',
    ];

    public const ABIERTA = 'abierta';

    public const RESUELTA = 'resuelta';

    // El estado, la resolución y las fotos no van aquí: los cambia solo App\Services\Incidencias
    protected $fillable = ['package_id', 'codigo', 'tipo', 'aviso', 'descripcion', 'anotada_por'];

    /** Recién anotada, abierta (también en el modelo, no solo en la base: así se ve sin volver a leerla). */
    protected $attributes = ['estado' => self::ABIERTA];

    protected function casts(): array
    {
        return [
            'fotos' => 'array',
            'resuelta_at' => 'datetime',
        ];
    }

    public function paquete(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function anotadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anotada_por');
    }

    public function resueltaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resuelta_por');
    }

    public function scopeAbiertas(Builder $query): Builder
    {
        return $query->where('estado', self::ABIERTA);
    }

    public function abierta(): bool
    {
        return $this->estado === self::ABIERTA;
    }

    /** "Dañado", "Perdido"… (lo guardado, si un día se quitara un tipo de la lista). */
    public function tipoTexto(): string
    {
        return self::TIPOS[$this->tipo] ?? (string) $this->tipo;
    }
}
