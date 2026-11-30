<?php

namespace App\Filament\Resources\PromocionResource\Pages;

use App\Filament\Resources\PromocionResource;
use App\Models\Bitacora;
use App\Models\Promocion;
use App\Services\Promociones;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

/** La lista de promociones, con «Nueva promoción» y «Editar» en una ventana. */
class ListPromociones extends ListRecords
{
    protected static string $resource = PromocionResource::class;

    protected ?string $subheading = 'Encendida, «Cobrar» sugiere el precio con el descuento y en Paquetes → Retiro en oficina aparece «Ofrecer promoción». Una encendida a la vez: al encender otra, la de antes se apaga.';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nueva promoción')
                ->modalWidth('xl')
                ->after(function (Promocion $record): void {
                    Bitacora::anotar('ajustes', 'Creó la promoción «' . $record->nombre . '»', $record, [
                        Bitacora::dato('Descuento', Promociones::descuento($record)),
                    ]);
                }),
        ];
    }
}
