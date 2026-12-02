<?php

namespace App\Filament\Widgets\Resumen;

use App\Services\ResumenNegocio;
use App\Support\Permisos;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * «Hoy en la oficina»: lo registrado, lo entregado y lo cobrado hoy, entre todos. Va arriba de Inicio y no depende del
 * período que se elija abajo.
 *
 * Hasta el 2 de diciembre era «Tu turno de hoy» (lo que registró, entregó y cobró la persona de la sesión), y era lo
 * único que veía caja. Ese día Franz pidió que todos vean lo mismo, y eligió cambiar ese bloque por lo de todos.
 *
 * Las cuentas son las del resumen (App\Services\ResumenNegocio): con el período en «Hoy», los bloques de abajo dicen los
 * mismos números. Lo cobrado va con las correcciones en el día del cobro que corrigen, como todo Inicio: el libro de
 * caja y «Caja ahora» siguen con la fecha de verdad de cada ajuste.
 */
class HoyEnLaOficina extends BaseWidget
{
    protected static ?int $sort = 1;
    protected static ?string $pollingInterval = null;

    /** Administradores y caja ven el mismo resumen (App\Support\Permisos). */
    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_RESUMEN);
    }

    public function getHeading(): ?string
    {
        return 'Hoy en la oficina';
    }

    protected function getStats(): array
    {
        $hoy = today();

        $paquetes = ResumenNegocio::operacion($hoy, $hoy);
        $cobros = ResumenNegocio::ingresos($hoy, $hoy);

        $enOficina = $paquetes['entregados'] - $paquetes['domicilios'];

        return [
            Stat::make('Registrados hoy', $paquetes['recibidos'])
                ->description($paquetes['recibidos'] === 1 ? 'paquete, entre todos' : 'paquetes, entre todos'),

            Stat::make('Entregados hoy', $paquetes['entregados'])
                ->description($enOficina . ' en la oficina · ' . $paquetes['domicilios'] . ' a domicilio'),

            Stat::make('Cobrado hoy', 'Bs ' . number_format($cobros['total'], 2))
                ->description('Efectivo Bs ' . number_format($cobros['efectivo'], 2) . ' · QR Bs ' . number_format($cobros['qr'], 2)),
        ];
    }
}
