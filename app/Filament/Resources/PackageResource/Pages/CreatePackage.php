<?php

namespace App\Filament\Resources\PackageResource\Pages;
use Filament\Notifications\Notification;
use App\Filament\Resources\PackageResource;
use Filament\Actions;
use Filament\Resources\Pages\CreateRecord;

class CreatePackage extends CreateRecord
{
    protected static string $resource = PackageResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['registrado_por'] = auth()->id();

        return $data;
    }
    protected function afterCreate(): void
    {
        $enviado = $this->record->enviarTicketPorWhatsapp();

        if ($enviado) {
            Notification::make()
                ->title('Ticket enviado por WhatsApp')
                ->success()
                ->send();
        } else {
            Notification::make()
                ->title('El paquete se registró, pero el WhatsApp no pudo enviarse')
                ->body('Verifica el número del destinatario o reenvía el ticket manualmente desde el listado.')
                ->warning()
                ->persistent()
                ->send();
        }
    }
}
