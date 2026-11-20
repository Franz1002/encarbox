<?php

namespace App\Filament\Widgets\Domicilios;

use App\Services\CobroDomicilio;
use App\Services\ReporteDomicilios;
use App\Services\ResumenNegocio;
use App\Support\Domicilio;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;

/** Arriba del reporte de domicilios: entregados, lo cobrado, cuántos llegaron a tiempo y cuántos "no estaba". */
class ResumenStats extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 1;

    protected static ?string $pollingInterval = null;

    protected int | string | array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_REPORTES);
    }

    public function getHeading(): ?string
    {
        return 'Domicilios · ' . Periodo::resolver($this->filters)['etiqueta'];
    }

    protected function getStats(): array
    {
        $p = Periodo::resolver($this->filters);
        $r = ReporteDomicilios::resumen($p['desde'], $p['hasta']);
        $antes = ReporteDomicilios::resumen($p['desde_ant'], $p['hasta_ant']);
        $variacion = ResumenNegocio::variacion($r['entregados'], $antes['entregados']);
        $tarde = $r['con_dia'] - $r['a_tiempo'];
        $salidas = $r['entregados'] + $r['no_estaba'];

        return [
            Stat::make('Entregados a domicilio', $r['entregados'])
                ->description($variacion['texto'])
                ->descriptionIcon($variacion['icono'])
                ->color($variacion['color']),

            Stat::make('Cobrado por domicilios', CobroDomicilio::bs($r['cobrado']))
                // Lo de la caja, por la fecha del pago: puede no coincidir con lo de las entregas de abajo
                ->description('En la caja, sin el almacenaje y con las devoluciones restadas'),

            Stat::make('Entregados a tiempo', $r['con_dia'] > 0 ? $r['a_tiempo'] . ' de ' . $r['con_dia'] : '—')
                ->description(match (true) {
                    $r['con_dia'] === 0 => 'El día que se le dijo al cliente',
                    $tarde === 0 => 'Todos el día que se le dijo al cliente',
                    $tarde === 1 => '1 llegó después del día que se le dijo',
                    default => $tarde . ' llegaron después del día que se le dijo',
                })
                ->color($tarde > 0 ? 'warning' : 'gray'),

            // Se anota desde el 18 de noviembre: con un período anterior, se dice, para no leer un cero de más
            Stat::make('No estaba', $r['no_estaba'])
                ->description(match (true) {
                    ReporteDomicilios::noEstabaIncompleto($p['desde']) => 'Se anotan desde el ' . Domicilio::fechaLegible(Carbon::parse(ReporteDomicilios::NO_ESTABA_DESDE)),
                    $r['no_estaba'] === 0 => 'Ninguno en este período',
                    default => (int) round(100 * $r['no_estaba'] / $salidas) . '% de las salidas',
                }),
        ];
    }
}
