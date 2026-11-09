<?php

namespace App\Exports;

use App\Filament\Resources\PackageResource;
use App\Models\Movimiento;
use App\Services\InformeCaja;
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
        ];
    }

    private function hojaResumen(array $d): HojaTabla
    {
        $filas = [];

        foreach ($d['por_tipo'] as $fila) {
            $filas[] = [$fila['tipo'], $fila['cantidad'], $fila['efectivo'], $fila['qr'], $fila['total']];
        }

        $totales = $d['totales'];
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
                Movimiento::TIPOS[$m->tipo] ?? $m->tipo,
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

        $columnas = ['almacenaje', 'recargo', 'domicilio', 'ajuste', 'efectivo', 'qr', 'total'];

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

        $dinero = array_fill_keys(['B', 'C', 'D', 'E', 'F', 'G', 'H'], self::DINERO);

        return new HojaTabla(
            'Por día',
            ['Fecha', 'Registro', 'Recargo', 'Domicilio', 'Ajuste', 'Efectivo', 'QR', 'Total (Bs)', 'Movimientos'],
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
}