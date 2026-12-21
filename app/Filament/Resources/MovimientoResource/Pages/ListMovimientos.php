<?php

namespace App\Filament\Resources\MovimientoResource\Pages;

use App\Exports\InformeContador;
use App\Filament\Resources\MovimientoResource;
use App\Filament\Resources\MovimientoResource\Widgets\ResumenCaja;
use App\Services\InformeCaja;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions;
use Filament\Forms;
use Filament\Pages\Concerns\ExposesTableToWidgets;
use Filament\Resources\Pages\ListRecords;
use Maatwebsite\Excel\Facades\Excel;

class ListMovimientos extends ListRecords
{
    use ExposesTableToWidgets;

    protected static string $resource = MovimientoResource::class;

    protected function getHeaderWidgets(): array
    {
        return [
            ResumenCaja::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('informe_excel')
                ->label('Informe Excel (contador)')
                ->icon('heroicon-o-table-cells')
                ->modalHeading('Informe para el contador (Excel)')
                ->modalDescription('Incluye el resumen, todos los movimientos, los totales por día y por usuario, y la hoja de montos modificados y ajustes.')
                ->modalSubmitActionLabel('Descargar')
                ->form($this->camposPeriodo())
                ->action(function (array $data) {
                    $this->registrarExportacion('excel', $data);

                    return Excel::download(
                        new InformeContador($data['desde'], $data['hasta']),
                        // Con varias sucursales, el nombre dice de cuál (V4, parte 4c)
                        'libro-de-caja' . (\App\Services\Sucursales::hayVarias() && \App\Services\Sucursales::filtro() !== null
                            ? '_' . \Illuminate\Support\Str::slug(\App\Services\Sucursales::nombreDe(\App\Services\Sucursales::filtro()))
                            : '') . "_{$data['desde']}_a_{$data['hasta']}.xlsx"
                    );
                }),

            Actions\Action::make('informe_pdf')
                ->label('Informe PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->modalHeading('Informe de caja (PDF)')
                ->modalDescription('Resumen firmable con totales por tipo, por día y por usuario, y los montos modificados. El detalle de cada movimiento va en el Excel.')
                ->modalSubmitActionLabel('Descargar')
                ->form($this->camposPeriodo())
                ->action(function (array $data) {
                    $this->registrarExportacion('pdf', $data);

                    $pdf = Pdf::loadView('pdf.informe-caja', InformeCaja::generar($data['desde'], $data['hasta']))
                        ->setPaper('a4', 'landscape');

                    return response()->streamDownload(
                        fn () => print($pdf->output()),
                        "libro-de-caja_{$data['desde']}_a_{$data['hasta']}.pdf"
                    );
                }),
        ];
    }

    private function camposPeriodo(): array
    {
        return [
            Forms\Components\DatePicker::make('desde')
                ->label('Desde')
                ->default(now()->startOfMonth())
                ->maxDate(today())
                ->required(),

            Forms\Components\DatePicker::make('hasta')
                ->label('Hasta')
                ->default(today())
                ->maxDate(today())
                ->afterOrEqual('desde')
                ->required(),
        ];
    }

    private function registrarExportacion(string $formato, array $data): void
    {
        logger()->info('Informe de caja exportado', [
            'usuario' => auth()->id(),
            'formato' => $formato,
            'desde' => $data['desde'],
            'hasta' => $data['hasta'],
        ]);
    }
}