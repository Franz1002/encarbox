<?php

namespace App\Filament\Widgets\Resumen;

use App\Filament\Resources\CierreCajaResource;
use App\Filament\Resources\MovimientoResource;
use App\Services\ResumenNegocio;
use App\Support\Periodo;
use App\Support\Permisos;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;

class AtencionWidget extends Widget
{
    use InteractsWithPageFilters;

    protected static string $view = 'filament.widgets.resumen.atencion';

    protected static ?int $sort = 7;

    /** Administradores y caja ven el mismo resumen (App\Support\Permisos). */
    public static function canView(): bool
    {
        return Permisos::puede(Permisos::VER_RESUMEN);
    }

    protected function getViewData(): array
    {
        $p = Periodo::resolver($this->filters);
        $a = ResumenNegocio::atencion($p['desde'], $p['hasta']);
        $custodia = ResumenNegocio::custodia();

        $items = [];

        // Caja sin cerrar
        if ($a['sin_cerrar_n'] === 0) {
            $items[] = ['estado' => 'ok', 'texto' => 'La caja está cerrada al día', 'url' => CierreCajaResource::getUrl('index')];
        } else {
            $desde = Carbon::parse($a['sin_cerrar_desde']);
            $texto = $a['sin_cerrar_n'] . ' movimiento(s) sin cerrar desde el ' . $desde->format('d/m H:i')
                . ' (efectivo Bs ' . number_format($a['sin_cerrar_efectivo'], 2) . ')';

            $items[] = [
                'estado' => $desde->isToday() ? 'info' : 'warn',
                'texto' => $texto,
                'url' => CierreCajaResource::getUrl('index'),
            ];
        }

        // Paquetes muy antiguos
        $items[] = $custodia['viejos'] > 0
            ? ['estado' => 'warn', 'texto' => $custodia['viejos'] . ' paquete(s) llevan más de ' . $custodia['dias_viejos'] . ' días en custodia', 'url' => null]
            : ['estado' => 'ok', 'texto' => 'Ningún paquete lleva demasiado tiempo en custodia', 'url' => null];

        // Montos modificados
        $items[] = $a['modificados'] > 0
            ? ['estado' => 'warn', 'texto' => $a['modificados'] . ' cobro(s) con monto modificado en el período', 'url' => MovimientoResource::getUrl('index')]
            : ['estado' => 'ok', 'texto' => 'Sin montos modificados en el período', 'url' => null];

        // Ajustes manuales
        if ($a['ajustes'] > 0) {
            $items[] = ['estado' => 'info', 'texto' => $a['ajustes'] . ' ajuste(s) manual(es) de caja en el período', 'url' => MovimientoResource::getUrl('index')];
        }

        // Diferencias en los cierres de caja
        $items[] = $a['cierres_con_diferencia'] > 0
            ? [
                'estado' => 'warn',
                'texto' => $a['cierres_con_diferencia'] . ' cierre(s) con diferencia (suma Bs ' . number_format($a['diferencia_total'], 2) . ')',
                'url' => CierreCajaResource::getUrl('index'),
            ]
            : ['estado' => 'ok', 'texto' => 'Ningún cierre de caja con diferencia en el período', 'url' => null];

        return ['items' => $items];
    }
}