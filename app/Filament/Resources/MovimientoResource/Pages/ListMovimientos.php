<?php

namespace App\Filament\Resources\MovimientoResource\Pages;

use App\Filament\Resources\MovimientoResource;
use App\Filament\Resources\MovimientoResource\Widgets\ResumenCaja;
use Filament\Pages\Concerns\ExposesTableToWidgets;
use Filament\Resources\Pages\ListRecords;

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
}