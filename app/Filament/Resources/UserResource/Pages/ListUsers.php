<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Support\Pantalla;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Table;
use Livewire\Attributes\Locked;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    /**
     * En el celular la lista se muestra como tarjetas, igual que Paquetes (ver App\Support\Pantalla).
     * Se decide una vez, al abrir la página: si se gira el celular, la lista no cambia a medio usar.
     */
    #[Locked]
    public ?bool $comoTarjetas = null;

    public function table(Table $table): Table
    {
        return UserResource::tabla($table, $this->comoTarjetas());
    }

    protected function comoTarjetas(): bool
    {
        return $this->comoTarjetas ??= Pantalla::esCelular();
    }

    /** Con tarjetas, la marca del <body> que usa el estilo de las tarjetas (css/app-movil.css). */
    public function getExtraBodyAttributes(): array
    {
        return $this->comoTarjetas() ? ['class' => 'eb-usuarios-tarjetas'] : [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
