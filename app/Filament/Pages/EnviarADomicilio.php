<?php

namespace App\Filament\Pages;

use App\Models\Package;
use App\Services\DomicilioAMano;
use App\Support\Permisos;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

/**
 * Enviar un paquete a domicilio a mano (App\Services\DomicilioAMano, 23 de diciembre, a pedido de Franz): el cliente
 * llamó al corporativo y mandó su ubicación; el personal marca el lugar en el mapa, ve el precio sugerido por la
 * distancia por calle y arma el domicilio, sin que el cliente lo pida otra vez por WhatsApp. Elige cada vez entre
 * mandarle el QR o dejarlo para pagar en la puerta.
 *
 * No va en el menú: se abre desde «Enviar a domicilio» en Paquetes y en el panel del cliente de Conversaciones.
 */
class EnviarADomicilio extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Enviar a domicilio';

    protected static ?string $navigationIcon = 'heroicon-o-map-pin';

    protected static ?string $slug = 'enviar-a-domicilio';

    protected static string $view = 'filament.pages.enviar-a-domicilio';

    public ?Package $paquete = null;

    /** El celular del paquete llega en la dirección, para abrirlo desde la acción de Paquetes. */
    #[Url(as: 'paquete')]
    public ?int $paqueteId = null;

    /** Lo que pone el mapa (public/js/enviar-domicilio.js): la ubicación y el monto del domicilio, que se puede cambiar. */
    public ?float $lat = null;

    public ?float $lng = null;

    public string $referencia = '';

    public string $monto = '';

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::COBRAR);
    }

    public function mount(): void
    {
        abort_unless(Permisos::puede(Permisos::COBRAR), 403);

        $paquete = $this->paqueteId ? Package::find($this->paqueteId) : null;

        if ($paquete === null || ! DomicilioAMano::sePuede($paquete)) {
            Notification::make()
                ->title('Ese paquete no se puede enviar a domicilio')
                ->body('Tiene que estar esperando en la oficina, con celular, y no ser ya un domicilio.')
                ->warning()
                ->send();

            $this->redirect(\App\Filament\Resources\PackageResource::getUrl());

            return;
        }

        $this->paquete = $paquete;
    }

    public function mandarQr(): void
    {
        $this->armar('qr');
    }

    public function pagarEnLaPuerta(): void
    {
        $this->armar('puerta');
    }

    private function armar(string $modo): void
    {
        if ($this->paquete === null) {
            return;
        }

        if ($this->lat === null || $this->lng === null) {
            Notification::make()->title('Marca primero el lugar en el mapa')->warning()->send();

            return;
        }

        $resultado = DomicilioAMano::armar(
            $this->paquete,
            (float) $this->lat,
            (float) $this->lng,
            $this->referencia,
            (float) str_replace(',', '.', $this->monto),
            $modo,
            auth()->id(),
        );

        if (! ($resultado['ok'] ?? false)) {
            Notification::make()->title('No se pudo enviar a domicilio')->body($resultado['motivo'] ?? null)->danger()->send();

            return;
        }

        [$titulo, $cuerpo, $tipo] = match ($resultado['estado'] ?? '') {
            'qr_enviado' => ['Listo: se le mandó el QR por WhatsApp', 'El cliente paga por adelantado. Lo ves en el Mapa de domicilios.', 'success'],
            'qr_sin_enviar' => ['Domicilio armado, pero el QR no salió', 'Pasaron 24 horas desde su último mensaje: envíaselo a mano desde el Mapa de domicilios.', 'warning'],
            'puerta' => ['Listo para pagar en la puerta', 'Asígnale un repartidor en el Mapa de domicilios; cobra al entregar, en efectivo o con QR.', 'success'],
            'sin_costo' => ['Domicilio sin costo, listo', 'Prográmalo y asígnale un repartidor en el Mapa de domicilios.', 'success'],
            default => ['Domicilio armado', '', 'success'],
        };

        $aviso = Notification::make()->title($titulo);
        $aviso = $cuerpo !== '' ? $aviso->body($cuerpo) : $aviso;
        $aviso->{$tipo}()->send();

        $this->redirect(MapaDomicilios::getUrl());
    }

    protected function getViewData(): array
    {
        return [
            'oficina' => config('encarbox.oficina'),
            'urlCotizar' => route('filament.admin.enviar-domicilio.cotizar'),
        ];
    }
}
