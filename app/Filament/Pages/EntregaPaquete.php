<?php

namespace App\Filament\Pages;

use App\Models\Package;
use Filament\Pages\Page;
use Filament\Notifications\Notification;
use App\Support\Telefono;

class EntregaPaquete extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-truck';
    protected static ?string $navigationLabel = 'Entregar paquete';
    protected static ?string $title = 'Entregar paquete';

    protected static string $view = 'filament.pages.entrega-paquete';

    public string $busqueda = 'ENB-';
    public ?Package $paquete = null;
    public string $telefonoVerificacion = '';
    public bool $ocultarSugerencias = false;

    public function mount(): void
    {
        $this->busqueda = 'ENB-';
    }

    public function updatedBusqueda(): void
    {
        if (!str_starts_with($this->busqueda, 'ENB-') && $this->busqueda !== '') {
            $this->busqueda = 'ENB-' . strtoupper($this->busqueda);
        }

        $this->paquete = null;
        $this->ocultarSugerencias = false;
    }

    public function getSugerenciasProperty()
    {
        if ($this->ocultarSugerencias || strlen($this->busqueda) <= 4) {
            return collect();
        }

        return Package::where('estado', 'pendiente')
            ->where('codigo', 'like', strtoupper($this->busqueda) . '%')
            ->limit(5)
            ->get();
    }

    public function seleccionar(int $packageId): void
    {
        $this->paquete = Package::find($packageId);
        $this->busqueda = $this->paquete->codigo;
        $this->telefonoVerificacion = '';
        $this->ocultarSugerencias = true;
    }

    public function buscar(): void
    {
        $this->paquete = Package::where('codigo', strtoupper(trim($this->busqueda)))->first();

        if (!$this->paquete) {
            Notification::make()
                ->title('No se encontró ningún paquete con ese código')
                ->danger()
                ->send();
        }

        $this->telefonoVerificacion = '';
    }

    public function confirmarEntrega(): void
    {

        if (!$this->paquete) {
            return;
        }

        $ingresado = Telefono::normalizar($this->telefonoVerificacion);
        $guardado = Telefono::normalizar($this->paquete->destinatario_telefono);

        if ($ingresado === null || $ingresado !== $guardado) {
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


        Notification::make()
            ->title('Paquete entregado correctamente')
            ->success()
            ->send();

        $this->paquete = null;
        $this->busqueda = 'ENB-';
        $this->telefonoVerificacion = '';
    }
}
