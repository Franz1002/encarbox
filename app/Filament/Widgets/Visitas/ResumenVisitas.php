<?php

namespace App\Filament\Widgets\Visitas;

use App\Services\ResumenNegocio;
use App\Services\VisitasSitio;
use App\Support\Domicilio;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Arriba de las visitas del sitio: personas, visitas, páginas vistas y cuántos entran desde el celular. */
class ResumenVisitas extends StatsOverviewWidget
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
        return 'Visitas · ' . Periodo::resolver($this->filters)['etiqueta'];
    }

    protected function getStats(): array
    {
        $p = Periodo::resolver($this->filters);
        $r = VisitasSitio::resumen($p['desde'], $p['hasta']);
        $desde = VisitasSitio::desde();

        // Antes del primer día contado no hay con qué comparar: se dice desde cuándo se cuenta, para no leer un cero
        // de más
        $personas = Stat::make('Personas', $r['personas']);
        if ($desde === null) {
            $personas->description('Todavía no hay visitas contadas');
        } elseif ($desde->gt($p['desde_ant'])) {
            $personas->description('Se cuentan desde el ' . Domicilio::fechaLegible($desde));
        } else {
            $variacion = ResumenNegocio::variacion($r['personas'], VisitasSitio::resumen($p['desde_ant'], $p['hasta_ant'])['personas']);
            $personas->description($variacion['texto'])
                ->descriptionIcon($variacion['icono'])
                ->color($variacion['color']);
        }

        $equipos = array_sum($r['equipos']);
        $parte = fn (string $equipo): int => $equipos > 0 ? (int) round(100 * $r['equipos'][$equipo] / $equipos) : 0;
        $otros = collect(['computadora' => 'Computadora', 'tableta' => 'Tableta'])
            ->filter(fn (string $nombre, string $equipo): bool => $r['equipos'][$equipo] > 0)
            ->map(fn (string $nombre, string $equipo): string => $nombre . ' ' . $parte($equipo) . '%')
            ->join(' · ');

        return [
            // Cada persona, una vez por día (aproximado: sin cookies, se la reconoce por su conexión y su navegador)
            $personas,

            Stat::make('Visitas', $r['visitas'])
                ->description('Veces que entraron al sitio'),

            Stat::make('Páginas vistas', $r['paginas'])
                ->description($r['visitas'] > 0
                    ? str_replace('.', ',', (string) round($r['paginas'] / $r['visitas'], 1)) . ' por visita'
                    : 'Con las que vieron dentro del sitio'),

            Stat::make('Desde el celular', $equipos > 0 ? $parte('celular') . '%' : '—')
                ->description($otros !== '' ? $otros : 'De las personas'),
        ];
    }
}
