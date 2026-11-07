<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class HojaTabla implements FromArray, WithTitle, WithHeadings, ShouldAutoSize, WithStyles, WithColumnFormatting
{
    /**
     * @param  array<int, string>  $encabezados
     * @param  array<int, array<int, mixed>>  $filas
     * @param  array<string, string>  $formatos      Columna => formato (ej.: 'C' => '#,##0.00')
     * @param  array<int, int>  $filasNegrita        Números de fila de Excel (1 = encabezado)
     */
    public function __construct(
        private string $titulo,
        private array $encabezados,
        private array $filas,
        private array $formatos = [],
        private array $filasNegrita = [],
    ) {}

    public function array(): array
    {
        return $this->filas;
    }

    public function title(): string
    {
        return $this->titulo;
    }

    public function headings(): array
    {
        return $this->encabezados;
    }

    public function columnFormats(): array
    {
        return $this->formatos;
    }

    public function styles(Worksheet $hoja)
    {
        $ultimaColumna = Coordinate::stringFromColumnIndex(count($this->encabezados));

        $hoja->getStyle("A1:{$ultimaColumna}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1F2937']],
        ]);

        foreach ($this->filasNegrita as $fila) {
            $hoja->getStyle("A{$fila}:{$ultimaColumna}{$fila}")->getFont()->setBold(true);
        }

        $hoja->freezePane('A2');

        return [];
    }
}