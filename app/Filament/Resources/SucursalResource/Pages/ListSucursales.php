<?php

namespace App\Filament\Resources\SucursalResource\Pages;

use App\Filament\Resources\SucursalResource;
use App\Models\Bitacora;
use App\Models\Sucursal;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

/** La lista de sucursales, con «Nueva sucursal» y «Editar» en una ventana. */
class ListSucursales extends ListRecords
{
    protected static string $resource = SucursalResource::class;

    protected ?string $subheading = 'La dirección, la ubicación, los celulares y el horario de cada oficina. Lo de la principal sale en el sitio, los tickets y los mensajes de WhatsApp.';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nueva sucursal')
                ->modalWidth('2xl')
                ->mutateFormDataUsing(function (array $data): array {
                    $data = SucursalResource::preparar($data);
                    SucursalResource::revisarActivacion($data);

                    return $data;
                })
                ->after(function (Sucursal $record): void {
                    Bitacora::anotar('ajustes', 'Creó la sucursal «' . $record->nombre . '»', $record, collect(SucursalResource::paraLaBitacora($record))
                        ->filter(fn (string $valor): bool => $valor !== '')
                        ->map(fn (string $valor, string $campo): array => Bitacora::dato($campo, $valor))
                        ->values()
                        ->all());
                }),
        ];
    }
}
