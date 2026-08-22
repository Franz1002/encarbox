<?php

namespace App\Filament\Pages;

use App\Models\Package;
use Filament\Pages\Page;
use Filament\Notifications\Notification;

class EntregaPaquete extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-truck';
    protected static ?string $navigationLabel = 'Entregar paquete';
    protected static ?string $title = 'Entregar paquete';

    protected static string $view = 'filament.pages.entrega-paquete';

    public string $busqueda = '';
    public ?Package $paquete = null;
    public string $telefonoVerificacion = '';

    public function buscar(): void
    {
        $this->paquete = Package::where('codigo', trim($this->busqueda))
            ->orWhere('destinatario_telefono', trim($this->busqueda))
            ->first();

        if (! $this->paquete) {
            Notification::make()
                ->title('No se encontró ningún paquete con ese código o celular')
                ->danger()
                ->send();
        }

        $this->telefonoVerificacion = '';
    }

    public function confirmarEntrega(): void
    {
        if (! $this->paquete) {
            return;
        }

        if (trim($this->telefonoVerificacion) !== $this->paquete->destinatario_telefono) {
            Notification::make()
                ->title('El celular no coincide con el registrado. Verifica antes de entregar.')
                ->danger()
                ->send();

            return;
        }

        if ($this->paquete->estado === 'entregado') {
            Notification::make()
                ->title('Este paquete ya fue entregado anteriormente')
                ->warning()
                ->send();

            return;
        }

        $this->paquete->update([
            'estado' => 'entregado',
            'entregado_por' => auth()->id(),
            'fecha_entrega' => now(),
        ]);

        $this->paquete->avisarEntregaAlRemitente();

        Notification::make()
            ->title('Paquete entregado correctamente')
            ->success()
            ->send();

        $this->paquete = null;
        $this->busqueda = '';
        $this->telefonoVerificacion = '';
    }
}
