<?php

namespace App\Exports;

use App\Models\Package;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ArqueoExport implements FromView, WithStyles
{
    public function __construct(
        protected string $desde,
        protected string $hasta,
    ) {}

    public function view(): View
    {
        $paquetes = Package::whereDate('created_at', '>=', $this->desde)
            ->whereDate('created_at', '<=', $this->hasta)
            ->orderBy('created_at')
            ->get();

        return view('exports.arqueo', [
            'paquetes' => $paquetes,
            'desde' => $this->desde,
            'hasta' => $this->hasta,
            'total' => $paquetes->sum('costo_almacenaje'),
        ]);
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true, 'size' => 14]],
        ];
    }
}