<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function afterSave(): void
    {
        // Nadie puede quitarse a sí mismo el rol de administrador
        if ($this->record->getKey() !== auth()->id() && filled($this->data['rol'] ?? null)) {
            $this->record->syncRoles([$this->data['rol']]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}