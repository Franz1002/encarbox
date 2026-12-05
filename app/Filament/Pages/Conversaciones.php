<?php

namespace App\Filament\Pages;

use App\Models\Package;
use App\Models\RespuestaRapida;
use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\ArchivosWhatsapp;
use App\Services\WhatsApp\Conversaciones as Servicio;
use App\Support\Permisos;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;

/**
 * Las conversaciones del número de WhatsApp de Encarbox, como en WhatsApp Web: a la izquierda las
 * personas, a la derecha los mensajes, y abajo un campo para responder mientras WhatsApp lo permite
 * (24 horas desde el último mensaje del cliente). Todo sale de App\Services\WhatsApp\Conversaciones.
 *
 * Se actualiza sola cada 10 segundos. Abrir una conversación la marca como leída para todo el personal, y en el
 * celular del cliente sus mensajes se ponen en azul.
 *
 * Desde el 28 de noviembre (a pedido de Franz, «que parezca más un WhatsApp»): las fotos, audios, videos y documentos
 * se ven adentro; las reacciones, pegadas a su mensaje; la cita del mensaje al que responde; las palomitas; el texto
 * de verdad de las plantillas; la ubicación y los contactos. Y se responde también con una foto o un documento (📎) y
 * con las respuestas rápidas (⚡), que arma un administrador en WhatsApp → Respuestas rápidas.
 */
class Conversaciones extends Page
{
    use WithFileUploads;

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

    /** El filtro de arriba de la lista: todos, sin_leer o escribieron (Servicio::FILTROS). */
    public string $filtro = 'todos';

    /** Cuántas conversaciones se muestran: «Ver más» suma otras 80. */
    public int $mostrar = Servicio::MAXIMO_EN_LISTA;

    public string $texto = '';

    /** La foto o el documento elegido para mandar (📎 o la cámara), con el texto como lo de debajo. */
    public ?TemporaryUploadedFile $adjunto = null;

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

        // Los archivos de hace más de 90 días se borran solos (lo eligió Franz), de a poco, sin tarea programada
        if (random_int(1, 50) === 1) {
            try {
                ArchivosWhatsapp::olvidarViejos();
            } catch (Throwable $e) {
                Log::warning('WhatsApp: no se pudieron borrar los archivos viejos de Conversaciones: ' . $e->getMessage());
            }
        }
    }

    public function abrir(string $telefono): void
    {
        if (! $this->existe($telefono)) {
            return;
        }

        $this->telefono = $telefono;
        $this->texto = '';
        $this->adjunto = null;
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

    public function filtrar(string $filtro): void
    {
        $this->filtro = array_key_exists($filtro, Servicio::FILTROS) ? $filtro : 'todos';
        $this->mostrar = Servicio::MAXIMO_EN_LISTA;
    }

    /** Al cambiar la búsqueda, se empieza otra vez por las primeras. */
    public function updatedBuscar(): void
    {
        $this->mostrar = Servicio::MAXIMO_EN_LISTA;
    }

    /** «Ver más», al final de la lista: las 80 que siguen. */
    public function verMas(): void
    {
        $this->mostrar = min($this->mostrar + Servicio::MAXIMO_EN_LISTA, 5000);
    }

    /** En el celular: volver a la lista. */
    public function cerrar(): void
    {
        $this->telefono = null;
        $this->texto = '';
        $this->adjunto = null;
    }

    /** Quita la foto o el documento elegido, sin mandarlo. */
    public function quitarAdjunto(): void
    {
        $this->adjunto = null;
    }

    /** Al elegir un archivo: si no se puede mandar, se dice al momento y no queda elegido. */
    public function updatedAdjunto(): void
    {
        if ($this->adjunto === null) {
            return;
        }

        $mime = strtolower((string) $this->adjunto->getMimeType());

        $motivo = match (true) {
            ! in_array($mime, ArchivosWhatsapp::FOTOS, true) && ! isset(ArchivosWhatsapp::DOCUMENTOS[$mime]) => 'Solo se pueden mandar fotos (JPG, PNG o WEBP) y documentos (PDF, Word, Excel o texto).',
            (int) $this->adjunto->getSize() > ArchivosWhatsapp::MAX_BYTES_ENVIO => 'El archivo pesa más de 10 MB.',
            default => null,
        };

        if ($motivo !== null) {
            $this->adjunto = null;

            Notification::make()->title('No se puede mandar ese archivo')->body($motivo)->warning()->send();
        }
    }

    public function enviar(): void
    {
        if ($this->telefono === null) {
            return;
        }

        // Quien responde leyó lo que había
        Servicio::marcarVista($this->telefono);

        $conArchivo = $this->adjunto !== null;
        $envio = $conArchivo
            ? Servicio::responderConArchivo($this->telefono, $this->adjunto, $this->texto, auth()->id())
            : Servicio::responder($this->telefono, $this->texto, auth()->id());

        if ($envio['enviado']) {
            $this->texto = '';
            $this->adjunto = null;

            return;
        }

        Notification::make()
            ->title($conArchivo ? 'No se envió el archivo' : 'No se envió el mensaje')
            ->body($envio['motivo'])
            ->warning()
            ->send();
    }

    protected function getViewData(): array
    {
        $hilo = collect();
        $contacto = null;
        $abiertaHasta = null;
        $respuestas = [];

        if ($this->telefono !== null) {
            $hilo = Servicio::hilo($this->telefono);
            $contacto = Servicio::contacto($this->telefono);
            $abiertaHasta = Servicio::abiertaHasta($this->telefono);

            if ($abiertaHasta !== null) {
                $respuestas = $this->respuestasRapidas($contacto);
            }

            $ultimo = (int) ($hilo->last()['id'] ?? 0);

            if ($ultimo !== $this->ultimoDibujado) {
                $this->ultimoDibujado = $ultimo;
                $this->dispatch('wa-al-final');
            }
        }

        // Lo que llegue de afuera no puede pedir un filtro que no existe ni una lista sin fin
        if (! array_key_exists($this->filtro, Servicio::FILTROS)) {
            $this->filtro = 'todos';
        }
        $this->mostrar = max(Servicio::MAXIMO_EN_LISTA, min($this->mostrar, 5000));

        // Una de más, para saber si queda algo para «Ver más»
        $lista = Servicio::lista($this->buscar, $this->filtro, $this->mostrar + 1);
        $hayMas = $lista->count() > $this->mostrar;

        return [
            'lista' => $lista->take($this->mostrar),
            'hayMas' => $hayMas,
            'filtros' => Servicio::FILTROS,
            'cuentas' => Servicio::cuentas(),
            'hilo' => $hilo,
            'contacto' => $contacto,
            'abiertaHasta' => $abiertaHasta,
            'largoMaximo' => Servicio::LARGO_MAXIMO,
            'activo' => (bool) config('encarbox.whatsapp_api_enabled'),
            'respuestas' => $respuestas,
            'puedeArmarRespuestas' => Permisos::puede(Permisos::CAMBIAR_AJUSTES),
            'adjuntoDatos' => $this->datosDelAdjunto(),
        ];
    }

    /**
     * Las respuestas rápidas, ya con el nombre y el número de paquete de este cliente: {nombre} es su primer nombre (el
     * de sus paquetes o, si no, el de su WhatsApp) y {paquete}, el último que tiene esperando (o el último suyo).
     *
     * @return array<int, array{titulo: string, texto: string}>
     */
    private function respuestasRapidas(array $contacto): array
    {
        $respuestas = RespuestaRapida::query()->orderBy('orden')->orderBy('id')->get();

        if ($respuestas->isEmpty()) {
            return [];
        }

        $telefonos = ['+' . $this->telefono, $this->telefono];
        $paquete = Package::query()->whereIn('destinatario_telefono', $telefonos)->where('estado', 'pendiente')->latest('id')->value('codigo')
            ?? Package::query()->whereIn('destinatario_telefono', $telefonos)->latest('id')->value('codigo');
        $nombre = $contacto['nombre'] ?? $contacto['perfil'] ?? null;

        return $respuestas->map(fn (RespuestaRapida $r): array => [
            'titulo' => $r->titulo,
            'texto' => $r->para($nombre, $paquete),
        ])->all();
    }

    /** Lo que se muestra del archivo elegido, antes de mandarlo. */
    private function datosDelAdjunto(): ?array
    {
        if ($this->adjunto === null) {
            return null;
        }

        try {
            $mime = strtolower((string) $this->adjunto->getMimeType());

            return [
                'nombre' => $this->adjunto->getClientOriginalName(),
                'peso' => ArchivosWhatsapp::peso((int) $this->adjunto->getSize()),
                'foto' => in_array($mime, ArchivosWhatsapp::FOTOS, true),
                'vista' => in_array($mime, ArchivosWhatsapp::FOTOS, true) ? $this->adjunto->temporaryUrl() : null,
            ];
        } catch (Throwable) {
            return ['nombre' => 'Archivo', 'peso' => null, 'foto' => false, 'vista' => null];
        }
    }

    private function existe(string $telefono): bool
    {
        return preg_match('/^\d{6,20}$/', $telefono) === 1
            && WhatsappMensaje::where('telefono', $telefono)->exists();
    }
}
