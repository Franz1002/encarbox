<?php

namespace App\Filament\Widgets\Visitas;

use App\Services\VisitasSitio;
use App\Support\Domicilio;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Support\Carbon;

/**
 * Las personas que entraron al sitio, día por día; con un solo día («Hoy», «Ayer»), hora por hora. Así se ve si un
 * anuncio trajo gente y cuándo.
 */
class VisitasPorDiaChart extends ChartWidget
{
    use InteractsWithPageFilters;

    /**
     * El ámbar de la marca, un poco más oscuro: se lee sobre el fondo claro y el oscuro (el gráfico no lee las
     * variables del panel). Revisado con el validador de colores: contraste de al menos 3 a 1 en los dos.
     */
    private const COLOR = '#c27c15';

    protected static ?int $sort = 2;

    protected static ?string $pollingInterval = null;

    protected static ?string $maxHeight = '280px';

    protected int | string | array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_REPORTES);
    }

    public function getHeading(): ?string
    {
        return $this->unSoloDia() ? 'Personas por hora' : 'Personas por día';
    }

    public function getDescription(): ?string
    {
        if ($this->unSoloDia()) {
            return 'Cuántas personas entraron en cada hora.';
        }

        $desde = $this->desdeCuandoSeCuenta();

        return 'Cada persona cuenta una vez por día.'
            . ($desde !== null ? ' Se cuentan desde el ' . Domicilio::fechaLegible($desde) . '.' : '');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $p = Periodo::resolver($this->filters);

        if ($this->unSoloDia()) {
            $horas = VisitasSitio::porHora($p['desde']);
            $etiquetas = $horas->keys()->map(fn (int $hora): string => sprintf('%02d:00', $hora))->all();
            $personas = $horas->pluck('personas')->all();
        } else {
            // Los días de antes del contador no van: en cero parecería que no entró nadie
            $dias = VisitasSitio::porDia($this->desdeCuandoSeCuenta() ?? $p['desde'], $p['hasta']);
            $etiquetas = $dias->keys()->map(fn (string $dia): string => substr($dia, 8, 2) . '/' . substr($dia, 5, 2))->all();
            $personas = $dias->pluck('personas')->all();
        }

        return [
            'datasets' => [
                [
                    'label' => 'Personas',
                    'data' => $personas,
                    'backgroundColor' => self::COLOR,
                    // Sin el borde claro que el panel les pone a las barras
                    'borderWidth' => 0,
                    'borderRadius' => 4,
                    'maxBarThickness' => 40,
                ],
            ],
            'labels' => $etiquetas,
        ];
    }

    protected function getOptions(): array
    {
        return [
            // Una sola serie: el título ya dice qué es, sin la leyenda
            'plugins' => ['legend' => ['display' => false]],
            // El cartel aparece en toda la columna del día, no solo encima de la barra (en el celular, con el dedo)
            'interaction' => ['mode' => 'index', 'intersect' => false],
            'scales' => [
                'y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]],
                'x' => ['grid' => ['display' => false]],
            ],
        ];
    }

    private function unSoloDia(): bool
    {
        return Periodo::resolver($this->filters)['dias'] === 1;
    }

    /** El primer día contado, si cae dentro del período (después de su primer día); si no, null. */
    private function desdeCuandoSeCuenta(): ?Carbon
    {
        $p = Periodo::resolver($this->filters);
        $desde = VisitasSitio::desde();

        return $desde !== null && $desde->gt($p['desde']) && $desde->lte($p['hasta']) ? $desde : null;
    }
}
