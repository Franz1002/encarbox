<?php

namespace App\Filament\Resources\PackageResource\Pages;

use App\Filament\Resources\PackageResource;
use App\Models\Package;
use App\Models\Vendedor;
use App\Services\BitacoraPaquetes;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditPackage extends EditRecord
{
    protected static string $resource = PackageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Borrado, el paquete ya no está para mirarlo: la bitácora guarda cómo era
            Actions\DeleteAction::make()->after(fn (Package $record) => BitacoraPaquetes::borrado($record)),
        ];
    }

    /**
     * Lo que cambió con "Editar" queda en la bitácora. Si cambió el remitente, queda también en Vendedores (con su
     * nombre de ahora); si eso falla, el paquete se guardó igual.
     */
    protected function afterSave(): void
    {
        BitacoraPaquetes::editado($this->record);

        try {
            Vendedor::delPaquete($this->record);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
