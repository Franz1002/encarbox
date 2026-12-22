<?php

namespace App\Exports;

use App\Filament\Resources\PackageResource;
use App\Models\Movimiento;
use App\Services\InformeCaja;
use App\Services\SalidasCaja;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class InformeContador implements WithMultipleSheets
{
    private const DINERO = '#,##0.00';
    private const FECHA = 'dd/mm/yyyy';
    private const FECHA_HORA = 'dd/mm/yyyy hh:mm';

    public function __construct(
        private string $desde,
        private string $hasta,
    ) {
    }

    public function sheets(): array
    {
        $d = InformeCaja::generar($this->desde, $this->hasta);

        return [
            $this->hojaResumen($d),
            $this->hojaMovimientos($d),
            $this->hojaPorDia($d),
            $this->hojaPorUsuario($d),
            $this->hojaRevisar($d),
            // Lo que pidió el contador el 21 de diciembre (V4, parte 4c)
            $this->hojaSalidas($d),
            $this->hojaCierres($d),
            $this->hojaPaquetesPorTarifa($d),
            $this->hojaPaquetesPorCobrado($d),
            $this->hojaDomiciliosPorPrecio($d),
        ];
    }

    private function hojaResumen(array $d): HojaTabla
    {
        $filas = [];

        foreach ($d['por_tipo'] as $fila) {
            $filas[] = [$fila['tipo'], $fila['cantidad'], $fila['efectivo'], $fila['qr'], $fila['total']];
        }

        $totales = $d['totales'];

        // Los gastos y retiros, en negativo: el TOTAL queda como lo que entró menos lo que salió
        if ($totales['salidas_cantidad'] > 0 || $totales['salidas'] != 0) {
            $filas[] = ['Salidas (gastos y retiros)', $totales['salidas_cantidad'], $totales['salidas_efectivo'], $totales['salidas_qr'], $totales['salidas']];
        }

        $filas[] = ['TOTAL', $totales['cantidad'], $totales['efectivo'], $totales['qr'], $totales['total']];
        $filaTotal = count($filas) + 1; // + el encabezado

        $filas[] = ['', '', '', '', ''];
        $filas[] = ['Período', $d['desde']->format('d/m/Y') . ' al ' . $d['hasta']->format('d/m/Y'), '', '', ''];
        $filas[] = ['Generado el', $d['generado']->format('d/m/Y H:i'), '', '', ''];
        $filas[] = ['Generado por', $d['generado_por'], '', '', ''];
        $filas[] = ['Montos modificados', $totales['modificados'], '', '', ''];
        $filas[] = ['Ajustes manuales (Bs)', $totales['ajustes'], '', '', ''];

        return new HojaTabla(
            'Resumen',
            ['Tipo de cobro', 'Cantidad', 'Efectivo (Bs)', 'QR (Bs)', 'Total (Bs)'],
            $filas,
            ['C' => self::DINERO, 'D' => self::DINERO, 'E' => self::DINERO],
            [$filaTotal],
        );
    }

    private function hojaMovimientos(array $d): HojaTabla
    {
        $filas = [];

        foreach ($d['movimientos'] as $m) {
            $filas[] = [
                Date::dateTimeToExcel($m->fecha),
                SalidasCaja::etiqueta($m),
                $m->codigo,
                $m->lote,
                $m->concepto,
                $m->user_nombre,
                PackageResource::METODOS_PAGO[$m->metodo] ?? '',
                (float) $m->monto,
                $m->modificado ? 'Sí' : 'No',
                $m->calculado !== null ? (float) $m->calculado : null,
                $m->nota,
            ];
        }

        $negrita = [];

        if ($filas) {
            $ultima = count($filas) + 1;
            $negrita[] = $ultima + 1;
            $filas[] = ['', '', '', '', '', '', 'TOTAL', "=SUM(H2:H{$ultima})", '', '', ''];
        }

        return new HojaTabla(
            'Movimientos',
            ['Fecha', 'Tipo', 'Código', 'Recibo', 'Concepto', 'Cobró', 'Método', 'Monto (Bs)', 'Modificado', 'Calculado (Bs)', 'Nota'],
            $filas,
            ['A' => self::FECHA_HORA, 'H' => self::DINERO, 'J' => self::DINERO],
            $negrita,
        );
    }

    private function hojaPorDia(array $d): HojaTabla
    {
        // El almacenaje se guarda con el tipo 'registro' (etiqueta "Almacenaje")
        $valor = fn(array $r, string $clave): float => (float) match ($clave) {
            'almacenaje' => $r['registro'] ?? $r['almacenaje'] ?? 0,
            default => $r[$clave] ?? 0,
        };

        $columnas = ['almacenaje', 'recargo', 'domicilio', 'ajuste', 'salidas', 'efectivo', 'qr', 'total'];

        $filas = [];

        foreach ($d['por_dia'] as $r) {
            $fila = [Date::dateTimeToExcel($r['fecha'])];

            foreach ($columnas as $clave) {
                $fila[] = $valor($r, $clave);
            }

            $fila[] = (int) ($r['cantidad'] ?? 0);
            $filas[] = $fila;
        }

        $negrita = [];

        if ($filas) {
            $negrita[] = count($filas) + 2;

            $total = ['TOTAL'];

            foreach ($columnas as $clave) {
                $total[] = $d['por_dia']->sum(fn($r) => $valor($r, $clave));
            }

            $total[] = $d['por_dia']->sum(fn($r) => (int) ($r['cantidad'] ?? 0));
            $filas[] = $total;
        }

        $dinero = array_fill_keys(['B', 'C', 'D', 'E', 'F', 'G', 'H', 'I'], self::DINERO);

        return new HojaTabla(
            'Por día',
            ['Fecha', 'Registro', 'Recargo', 'Domicilio', 'Ajuste', 'Salidas', 'Efectivo', 'QR', 'Total (Bs)', 'Movimientos'],
            $filas,
            ['A' => self::FECHA] + $dinero,
            $negrita,
        );
    }

    private function hojaPorUsuario(array $d): HojaTabla
    {
        $filas = [];

        foreach ($d['por_usuario'] as $r) {
            $filas[] = [$r['usuario'], $r['cantidad'], $r['efectivo'], $r['qr'], $r['total']];
        }

        $negrita = [];

        if ($filas) {
            $negrita[] = count($filas) + 2;
            $filas[] = [
                'TOTAL',
                $d['por_usuario']->sum('cantidad'),
                $d['por_usuario']->sum('efectivo'),
                $d['por_usuario']->sum('qr'),
                $d['por_usuario']->sum('total'),
            ];
        }

        return new HojaTabla(
            'Por usuario',
            ['Usuario', 'Movimientos', 'Efectivo (Bs)', 'QR (Bs)', 'Total (Bs)'],
            $filas,
            ['C' => self::DINERO, 'D' => self::DINERO, 'E' => self::DINERO],
            $negrita,
        );
    }

    private function hojaRevisar(array $d): HojaTabla
    {
        $filas = [];

        foreach ($d['revisar'] as $m) {
            $filas[] = [
                Date::dateTimeToExcel($m->fecha),
                Movimiento::TIPOS[$m->tipo] ?? $m->tipo,
                $m->codigo,
                $m->lote,
                $m->user_nombre,
                (float) $m->monto,
                $m->calculado !== null ? (float) $m->calculado : null,
                $m->nota ?: $m->concepto,
            ];
        }

        return new HojaTabla(
            'Modificados y ajustes',
            ['Fecha', 'Tipo', 'Código', 'Recibo', 'Cobró', 'Monto (Bs)', 'Calculado (Bs)', 'Motivo / nota'],
            $filas,
            ['A' => self::FECHA_HORA, 'F' => self::DINERO, 'G' => self::DINERO],
        );
    }

    /** Las salidas por categoría (los retiros en su fila) y, debajo, cada una. En positivo: lo que salió. */
    private function hojaSalidas(array $d): HojaTabla
    {
        $filas = [];

        foreach ($d['salidas_por_categoria'] as $r) {
            $filas[] = [$r['categoria'], $r['cantidad'], $r['efectivo'], $r['cuenta'], $r['total'], '', ''];
        }

        $negrita = [];

        if ($filas) {
            $negrita[] = count($filas) + 2;
            $filas[] = ['TOTAL', $d['salidas_por_categoria']->sum('cantidad'), $d['salidas_por_categoria']->sum('efectivo'),
                $d['salidas_por_categoria']->sum('cuenta'), $d['salidas_por_categoria']->sum('total'), '', ''];
            $filas[] = ['', '', '', '', '', '', ''];
            $negrita[] = count($filas) + 2;
            $filas[] = ['Fecha', 'Qué', 'Detalle', 'De dónde', 'Monto (Bs)', 'Anotó', 'Recibo'];

            foreach ($d['salidas'] as $m) {
                // Como texto: la columna A de esta hoja también lleva las categorías, y no puede tener formato de fecha
                $filas[] = [
                    $m->fecha->format('d/m/Y H:i'),
                    SalidasCaja::etiqueta($m),
                    $m->concepto . (filled($m->nota) ? ' (' . $m->nota . ')' : ''),
                    SalidasCaja::DE_DONDE[$m->metodo] ?? ($m->esSalida() ? 'De un día ya cerrado' : $m->metodo),
                    -(float) $m->monto,
                    $m->user_nombre,
                    filled($m->comprobante) ? 'Con foto' : '',
                ];
            }
        } else {
            $filas[] = ['No hubo salidas en el período.', '', '', '', '', '', ''];
        }

        return new HojaTabla(
            'Salidas',
            ['Categoría', 'Cantidad', 'Efectivo (Bs)', 'De la cuenta (Bs)', 'Total (Bs)', '', ''],
            $filas,
            ['C' => self::DINERO, 'D' => self::DINERO, 'E' => self::DINERO],
            $negrita,
        );
    }

    /** Los cierres de caja del período. */
    private function hojaCierres(array $d): HojaTabla
    {
        $filas = [];

        foreach ($d['cierres'] as $c) {
            $filas[] = [
                Date::dateTimeToExcel($c->created_at),
                $c->sucursal?->nombre,
                $c->user_nombre,
                (int) $c->movimientos,
                (float) $c->fondo_inicial,
                (float) $c->efectivo_cobrado,
                (float) ($c->resumen['salidas'] ?? 0),
                (float) $c->efectivo_esperado,
                (float) $c->efectivo_contado,
                (float) $c->diferencia,
                (float) $c->retiro,
                (float) $c->fondo_final,
                (float) $c->qr_esperado,
                $c->nota,
            ];
        }

        return new HojaTabla(
            'Cierres',
            ['Fecha', 'Sucursal', 'Cerró', 'Movimientos', 'Fondo inicial', 'Cobrado en efectivo', 'Salidas', 'Esperado', 'Contado', 'Diferencia', 'Retiro al cerrar', 'Quedó de cambio', 'QR esperado', 'Nota'],
            $filas,
            ['A' => self::FECHA_HORA] + array_fill_keys(['E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M'], self::DINERO),
        );
    }

    /** Los paquetes entregados por su tarifa (lo pidió el contador: «cuántos de Bs 2, Bs 3, Bs 4, Bs 5…»). */
    private function hojaPaquetesPorTarifa(array $d): HojaTabla
    {
        $filas = [];

        foreach ($d['paquetes_por_tarifa'] as $r) {
            $filas[] = [$r['tarifa'], $r['paquetes'], $r['cobrado']];
        }

        $negrita = [];

        if ($filas) {
            $negrita[] = count($filas) + 2;
            $filas[] = ['TOTAL', $d['paquetes_por_tarifa']->sum('paquetes'), $d['paquetes_por_tarifa']->sum('cobrado')];
        }

        return new HojaTabla(
            'Paquetes por tarifa',
            ['Tarifa (Bs)', 'Paquetes entregados', 'Almacenaje cobrado (Bs)'],
            $filas,
            ['A' => self::DINERO, 'C' => self::DINERO],
            $negrita,
        );
    }

    /** Los mismos paquetes, por lo que se cobró por cada uno: uno de Bs 3 que estuvo dos semanas va en Bs 6. */
    private function hojaPaquetesPorCobrado(array $d): HojaTabla
    {
        $filas = [];

        foreach ($d['paquetes_por_cobrado'] as $r) {
            $filas[] = [$r['monto'], $r['paquetes'], $r['cobrado']];
        }

        $negrita = [];

        if ($filas) {
            $negrita[] = count($filas) + 2;
            $filas[] = ['TOTAL', $d['paquetes_por_cobrado']->sum('paquetes'), $d['paquetes_por_cobrado']->sum('cobrado')];
        }

        return new HojaTabla(
            'Paquetes por lo cobrado',
            ['Cobrado por paquete (Bs)', 'Paquetes entregados', 'Almacenaje cobrado (Bs)'],
            $filas,
            ['A' => self::DINERO, 'C' => self::DINERO],
            $negrita,
        );
    }

    /** Los domicilios entregados por su precio (el mismo pedido: «cuánto de domicilio»). */
    private function hojaDomiciliosPorPrecio(array $d): HojaTabla
    {
        $filas = [];

        foreach ($d['domicilios_por_precio'] as $r) {
            $filas[] = [$r['precio'], $r['domicilios'], $r['total']];
        }

        $negrita = [];

        if ($filas) {
            $negrita[] = count($filas) + 2;
            $filas[] = ['TOTAL', $d['domicilios_por_precio']->sum('domicilios'), $d['domicilios_por_precio']->sum('total')];
        }

        return new HojaTabla(
            'Domicilios por precio',
            ['Precio (Bs)', 'Domicilios entregados', 'Total (Bs)'],
            $filas,
            ['A' => self::DINERO, 'C' => self::DINERO],
            $negrita,
        );
    }
}
