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
        'registro' => 'Almacenaje',
        'recargo' => 'Recargo',
        'domicilio' => 'Domicilio',
        'ajuste' => 'Ajuste',
        // Las salidas (V4, parte 4c, 21 de diciembre; lo pidió el contador): un gasto o un retiro, en negativo
        'gasto' => 'Gasto',
        'retiro' => 'Retiro',
    ];

    /** Lo que sale de la caja (App\Services\SalidasCaja). Va en negativo, como una devolución. */
    public const SALIDAS = ['gasto', 'retiro'];

    /**
     * ¿Es plata que salió? Un gasto, un retiro o la corrección de uno (App\Services\SalidasCaja::corregir): esa es un
     * «ajuste», como toda corrección del libro, pero cuenta con las salidas y no con los cobros.
     */
    public function esSalida(): bool
    {
        return $this->tipoDeSalida() !== null;
    }

    /** «gasto» o «retiro», también en su corrección; null si no es una salida. */
    public function tipoDeSalida(): ?string
    {
        return $this->salida ?? (in_array($this->tipo, self::SALIDAS, true) ? $this->tipo : null);
    }

    public function scopeSalidas(Builder $consulta): Builder
    {
        return $consulta->where(fn (Builder $q) => $q->whereIn('tipo', self::SALIDAS)->orWhereNotNull('salida'));
    }

    /** Lo que no es una salida: los cobros, sus devoluciones y sus ajustes. */
    public function scopeCobros(Builder $consulta): Builder
    {
        return $consulta->whereNotIn('tipo', self::SALIDAS)->whereNull('salida');
    }

    /**
     * Las categorías de los gastos del 21 y 22 de diciembre. Desde ese día ya no se piden (Franz: «algo básico, como
     * gastos o retiros»): quedan para mostrar las de los que la tienen.
     */
    public const CATEGORIAS = [
        'transporte' => 'Transporte',
        'materiales' => 'Materiales',
        'servicios' => 'Servicios',
        'sueldos' => 'Sueldos',
        'otro' => 'Otro',
    ];

    /** El nombre del filtro por sucursal, para saltarlo donde hace falta (como en Package). */
    public const FILTRO_SUCURSAL = 'sucursal';

    protected $fillable = [
        'sucursal_id',
        'categoria',
        'comprobante',
        'corrige_id',
        'salida',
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
        // Cada oficina ve su caja en el panel (V4, parte 4c), con el mismo filtro que los paquetes
        // (App\Services\Sucursales::filtro). Las cuentas de la caja, además, piden la suya (Sucursales::deLaCaja)
        static::addGlobalScope(self::FILTRO_SUCURSAL, function (Builder $consulta): void {
            if (($sucursal = \App\Services\Sucursales::filtro()) !== null) {
                $consulta->where($consulta->getModel()->qualifyColumn('sucursal_id'), $sucursal);
            }
        });

        static::creating(function (Movimiento $movimiento) {
            $movimiento->fecha ??= now();

            // La caja del paquete (un cobro va a la caja de la oficina del paquete, aunque lo cobre un repartidor de
            // otra); sin paquete (una salida, un ajuste), la de quien lo anota
            if (empty($movimiento->sucursal_id)) {
                $delPaquete = $movimiento->package_id !== null
                    ? Package::withoutGlobalScope(Package::FILTRO_SUCURSAL)->whereKey($movimiento->package_id)->value('sucursal_id')
                    : null;

                $movimiento->sucursal_id = $delPaquete ?? \App\Services\Sucursales::deLaCaja() ?? \App\Services\Sucursales::paraRegistrar();
            }

            // Por defecto, cobra quien tiene la sesión iniciada
            if ($movimiento->user_id === null && auth()->check()) {
                $movimiento->user_id = auth()->id();
            }

            if ($movimiento->user_nombre === null && $movimiento->user_id !== null) {
                $movimiento->user_nombre = User::whereKey($movimiento->user_id)->value('name');
            }
        });

        // El libro de caja no se modifica ni se borra: las correcciones son "ajustes"
        static::updating(fn() => false);
        static::deleting(fn() => false);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    /** Solo los de esa caja (V4, parte 4c). */
    public function scopeDeLaCaja(Builder $consulta, ?int $sucursal): Builder
    {
        return $consulta->where($consulta->getModel()->qualifyColumn('sucursal_id'), $sucursal);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeEntreFechas(Builder $query, ?string $desde, ?string $hasta): Builder
    {
        return $query
            ->when($desde, fn($q) => $q->where('fecha', '>=', Carbon::parse($desde)->startOfDay()))
            ->when($hasta, fn($q) => $q->where('fecha', '<=', Carbon::parse($hasta)->endOfDay()));
    }
}