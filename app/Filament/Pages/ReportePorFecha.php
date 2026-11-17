<?php

namespace App\Filament\Pages;

use App\Exports\ArqueoExport;
use App\Models\Package;
use App\Support\Permisos;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportePorFecha extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';
    //protected static ?string $navigationLabel = 'Reportes';
        protected static ?string $navigationLabel = 'Reporte antiguo';
    protected static ?string $title = 'Reportes';

    protected static string $view = 'filament.pages.reporte-por-fecha';

    public string $desde = '';
    public string $hasta = '';

    public ?int $totalPaquetes = null;
    public ?float $totalRecaudado = null;
    public ?int $totalEntregados = null;
    public ?int $totalPendientes = null;

    public function mount(): void
    {
        $this->desde = now()->startOfMonth()->format('Y-m-d');
        $this->hasta = now()->format('Y-m-d');
        $this->generar();
    }

    public function generar(): void
    {
        $query = Package::entreFechas($this->desde, $this->hasta);

        $this->totalPaquetes = (clone $query)->count();
        $this->totalRecaudado = (clone $query)->sum('costo_almacenaje');
        $this->totalEntregados = (clone $query)->where('estado', 'entregado')->count();
        $this->totalPendientes = (clone $query)->where('estado', 'pendiente')->count();
    }

    public function arqueoDeHoy()
    {
        $hoy = now()->format('Y-m-d');
        return $this->descargarPdf($hoy, $hoy, "arqueo-{$hoy}.pdf");
    }

    public function arqueoDeHoyExcel()
    {
        $hoy = now()->format('Y-m-d');
        return Excel::download(new ArqueoExport($hoy, $hoy), "arqueo-{$hoy}.xlsx");
    }

    public function descargarRangoPdf()
    {
        return $this->descargarPdf($this->desde, $this->hasta, "reporte-{$this->desde}-a-{$this->hasta}.pdf");
    }

    public function descargarRangoExcel()
    {
        return Excel::download(new ArqueoExport($this->desde, $this->hasta), "reporte-{$this->desde}-a-{$this->hasta}.xlsx");
    }

    protected function descargarPdf(string $desde, string $hasta, string $nombreArchivo): StreamedResponse
    {
        $paquetes = Package::entreFechas($desde, $hasta)
            ->orderBy('created_at')
            ->get();

        $pdf = Pdf::loadView('pdf.arqueo', [
            'paquetes' => $paquetes,
            'desde' => $desde,
            'hasta' => $hasta,
            'total' => $paquetes->sum('costo_almacenaje'),
        ]);

        return response()->streamDownload(
            fn() => print ($pdf->output()),
            $nombreArchivo
        );
    }

    public static function canAccess(): bool
    {
        // Caja también lo ve desde el 17 de noviembre (App\Support\Permisos)
        return Permisos::puede(Permisos::VER_CAJA);
    }
}