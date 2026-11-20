<?php

namespace App\Filament\Pages;

use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\Conversaciones as Servicio;
use App\Support\Permisos;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

/**
 * Las conversaciones del número de WhatsApp de Encarbox, como en WhatsApp Web: a la izquierda las
 * personas, a la derecha los mensajes, y abajo un campo para responder mientras WhatsApp lo permite
 * (24 horas desde el último mensaje del cliente). Todo sale de App\Services\WhatsApp\Conversaciones.
 *
 * Se actualiza sola cada 10 segundos. Abrir una conversación la marca como leída para todo el personal.
 */
class Conversaciones extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?string $navigationGroup = 'WhatsApp';

    protected static ?string $navigationLabel = 'Conversaciones';

    protected static ?string $title = 'Conversaciones';

    protected static ?string $slug = 'whatsapp/conversaciones';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.conversaciones';

    /** El celular de la conversación abierta (como llega de Meta: 59170000000). Va en la dirección para poder compartirla. */
    #[Url(as: 'tel')]
    public ?string $telefono = null;

    public string $buscar = '';

    public string $texto = '';

    /** El último mensaje que ya se dibujó: cuando cambia, la pantalla baja sola hasta el final. */
    public int $ultimoDibujado = 0;

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::CONVERSACIONES);
    }

    /** En el menú: cuántas conversaciones tienen algo que el cliente escribió y nadie leyó. */
    public static function getNavigationBadge(): ?string
    {
        $cantidad = Servicio::conNovedades();

        return $cantidad > 0 ? (string) $cantidad : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Conversaciones con mensajes sin leer';
    }

    public function mount(): void
    {
        // El celular llega en la dirección: solo vale si de verdad hay mensajes con él
        if ($this->telefono !== null && ! $this->existe($this->telefono)) {
            $this->telefono = null;
        }

        // Abrir la página en una conversación (el "Ver" de la campana) es abrirla
        if ($this->telefono !== null) {
            Servicio::marcarVista($this->telefono);
        }
    }

    public function abrir(string $telefono): void
    {
        if (! $this->existe($telefono)) {
            return;
        }

        $this->telefono = $telefono;
        $this->texto = '';
        $this->ultimoDibujado = 0;

        // Quien la abre la está leyendo: deja de figurar como nueva para todos, y se apaga su aviso en la campana
        Servicio::marcarVista($telefono);
    }

    /**
     * Cada 10 segundos (wire:poll): trae lo nuevo y, si alguien la está mirando, da por leído lo que llegó. "Mirando":
     * la pestaña está a la vista y la usaron en los últimos 2 minutos (EncarboxSesion.mirando, public/js/sesion-inactiva.js).
     * Así una pestaña escondida, o una computadora que quedó con la conversación abierta y sin nadie, no apaga los avisos
     * de la campana de los demás: el mensaje sigue sin leer hasta que alguien lo ve.
     */
    public function refrescar(bool $mirando = false): void
    {
        if ($mirando && $this->telefono !== null) {
            Servicio::marcarVista($this->telefono);
        }
    }

    /** En el celular: volver a la lista. */
    public function cerrar(): void
    {
        $this->telefono = null;
        $this->texto = '';
    }

    public function enviar(): void
    {
        if ($this->telefono === null) {
            return;
        }

        // Quien responde leyó lo que había
        Servicio::marcarVista($this->telefono);

        $envio = Servicio::responder($this->telefono, $this->texto, auth()->id());

        if ($envio['enviado']) {
            $this->texto = '';

            return;
        }

        Notification::make()
            ->title('No se envió el mensaje')
            ->body($envio['motivo'])
            ->warning()
            ->send();
    }

    protected function getViewData(): array
    {
        $hilo = collect();
        $contacto = null;
        $abiertaHasta = null;

        if ($this->telefono !== null) {
            $hilo = Servicio::hilo($this->telefono);
            $contacto = Servicio::contacto($this->telefono);
            $abiertaHasta = Servicio::abiertaHasta($this->telefono);

            $ultimo = (int) ($hilo->last()['id'] ?? 0);

            if ($ultimo !== $this->ultimoDibujado) {
                $this->ultimoDibujado = $ultimo;
                $this->dispatch('wa-al-final');
            }
        }

        return [
            'lista' => Servicio::lista($this->buscar),
            'hilo' => $hilo,
            'contacto' => $contacto,
            'abiertaHasta' => $abiertaHasta,
            'largoMaximo' => Servicio::LARGO_MAXIMO,
            'activo' => (bool) config('encarbox.whatsapp_api_enabled'),
        ];
    }

    private function existe(string $telefono): bool
    {
        return preg_match('/^\d{6,20}$/', $telefono) === 1
            && WhatsappMensaje::where('telefono', $telefono)->exists();
    }
}
