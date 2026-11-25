<?php

namespace App\Filament\Resources\PackageResource\Pages;

use App\Filament\Resources\PackageResource;
use App\Models\Package;
use App\Models\Vendedor;
use App\Services\BitacoraPaquetes;
use App\Support\Telefono;
use Filament\Actions;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

class EditPackage extends EditRecord
{
    protected static string $resource = PackageResource::class;

    /**
     * El celular del destinatario como estaba al abrir: si se corrige, al guardar se ofrece enviarle el aviso al
     * número nuevo (25 de noviembre, a pedido de Franz). No se manda solo: cada aviso tiene costo.
     */
    #[Locked]
    public ?string $celularAntes = null;

    public function mount(int | string $record): void
    {
        parent::mount($record);

        $this->celularAntes = $this->record->destinatario_telefono;
    }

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

        $this->ofrecerAvisoAlNumeroNuevo();

        try {
            Vendedor::delPaquete($this->record);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Si el celular cambió y el paquete sigue en la oficina: «¿Enviar el aviso al número nuevo?», con su botón. */
    private function ofrecerAvisoAlNumeroNuevo(): void
    {
        $nuevo = $this->record->destinatario_telefono;
        $antes = $this->celularAntes;
        $this->celularAntes = $nuevo;

        if ($nuevo === $antes || ! PackageResource::puedeAvisarOtraVez($this->record)) {
            return;
        }

        Notification::make()
            ->title('Cambiaste el celular del destinatario')
            ->body(e(($antes ? 'Antes era el ' . Telefono::corto($antes) . '. ' : '')
                . '¿Le envías el aviso de su paquete al ' . Telefono::corto($nuevo) . ', con sus botones para elegir cómo recibirlo? Cada aviso tiene costo.'))
            ->icon('heroicon-o-chat-bubble-left-ellipsis')
            ->info()
            ->persistent()
            ->actions([
                Action::make('enviar')
                    ->label('Enviar el aviso al número nuevo')
                    ->button()
                    ->dispatch('aviso-al-numero-nuevo')
                    ->close(),
                Action::make('no')
                    ->label('Ahora no')
                    ->color('gray')
                    ->close(),
            ])
            ->send();
    }

    /** El botón del aviso de arriba. Revisa el permiso otra vez: el evento se puede mandar desde el navegador. */
    #[On('aviso-al-numero-nuevo')]
    public function enviarAvisoAlNumeroNuevo(): void
    {
        PackageResource::enviarAvisoOtraVez($this->record->refresh());
    }
}
