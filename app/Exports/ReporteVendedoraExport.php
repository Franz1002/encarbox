<?php

namespace App\Exports;

use App\Models\Package;
use App\Models\Vendedor;
use App\Services\ReporteVendedora;
use App\Services\ResumenDelMes;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * El reporte de un mes de una vendedora, en Excel (App\Services\ReporteVendedora): una hoja con los números y otra con
 * cada paquete, para sus cuentas. Sin los celulares de sus clientes.
 */
class ReporteVendedoraExport implements WithMultipleSheets
{
    public function __construct(private Vendedor $vendedor, private array $reporte)
    {
    }

    public function sheets(): array
    {
        $r = $this->reporte;
        $numeros = array_values(array_filter([
            ['Tienda', (string) $this->vendedor->nombre],
            ['Mes', ResumenDelMes::etiqueta($r['mes'])],
            ['Paquetes que dejó', $r['dejados']],
            ['Entregados', $r['entregados']],
            ['Entregados en la oficina', $r['en_oficina']],
            ['Entregados a domicilio', $r['a_domicilio']],
            ['Por entregar', $r['por_entregar']],
            $r['vencidos'] > 0 ? ['Pasaron el plazo de custodia', $r['vencidos']] : null,
            $r['devueltos'] > 0 ? ['Se los devolvimos', $r['devueltos']] : null,
            $r['enviados'] > 0 ? ['Enviados a otro lugar', $r['enviados']] : null,
            $r['dias'] !== null ? ['Días que tardan en recoger, en promedio', $r['dias']] : null,
            $r['pagado'] > 0 ? ['Almacenaje que pagó al dejarlos (Bs)', $r['pagado']] : null,
        ]));

        foreach ($r['semanas'] as $semana) {
            $numeros[] = ["Semana: {$semana['texto']}", "{$semana['entregados']} entregados de {$semana['dejados']}"];
        }

        foreach ($r['clientes'] as $cliente) {
            $numeros[] = ["Cliente: {$cliente['nombre']}", $cliente['paquetes']];
        }

        return [
            new HojaDeDatos('Resumen', ['Dato', 'Valor'], $numeros),
            new HojaDeDatos('Paquetes', ['Fecha', 'Número', 'Cliente', 'Qué es', 'Estado', 'Cómo lo recibió', 'Fecha de entrega'],
                $r['paquetes']->map(fn (Package $p): array => [
                    $p->created_at->format('d/m/Y'),
                    (string) $p->codigo,
                    (string) $p->destinatario_nombre,
                    (string) $p->descripcion,
                    $p->estado === 'entregado' ? 'Entregado' : ReporteVendedora::comoVa($p),
                    $p->estado === 'entregado' ? ($p->domicilio ? 'A domicilio' : 'En la oficina') : '',
                    $p->estado === 'entregado' && $p->fecha_entrega !== null ? Carbon::parse($p->fecha_entrega)->format('d/m/Y') : '',
                ])->all()),
        ];
    }
}
