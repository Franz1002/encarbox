<?php

namespace App\Filament\Pages;

use App\Models\Bitacora;
use App\Models\Sorteo as SorteoModelo;
use App\Models\SorteoParticipante;
use App\Services\Sorteos;
use App\Services\WhatsApp\CloudApi;
use App\Support\Permisos;
use App\Support\Telefono;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * «Sorteo» (24 de diciembre, a pedido de Franz, para el live de TikTok): abrir y cerrar las inscripciones, ver quiénes
 * participan y la lista de ganadores para entregar los premios. La ruleta va aparte, en encarbox.org/sorteo, para que al
 * compartir la pantalla no se vea el panel. Todo lo hace App\Services\Sorteos. Administradores y caja.
 */
class Sorteo extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-gift';

    protected static ?string $navigationLabel = 'Sorteo';

    protected static ?string $navigationGroup = 'WhatsApp';

    protected static ?int $navigationSort = 90;

    protected static ?string $title = 'Sorteo';

    protected static ?string $slug = 'sorteo';

    protected static string $view = 'filament.pages.sorteo';

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::SORTEO);
    }

    public function getSubheading(): ?string
    {
        return 'Se escribe «encarbox» al ' . Telefono::corto('+' . config('encarbox.sitio.whatsapp_sistema')) . ' por WhatsApp y se entra solo a la ruleta.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('ruleta')
                ->label('Abrir la ruleta')
                ->icon('heroicon-o-play')
                ->url(route('sorteo'), shouldOpenInNewTab: true),
            Action::make('abrir')
                ->label('Abrir inscripciones')
                ->icon('heroicon-o-lock-open')
                ->visible(fn (): bool => ! Sorteos::actual()?->abierto)
                ->requiresConfirmation()
                ->modalDescription('Desde ahora, quien escriba «encarbox» entra a la ruleta (solo clientes, o todos si marcas la casilla). También entran los que ya lo escribieron hoy.')
                ->action(fn () => $this->abrir()),
            Action::make('cerrar')
                ->label('Cerrar inscripciones')
                ->icon('heroicon-o-lock-closed')
                ->color('gray')
                ->visible(fn (): bool => (bool) Sorteos::actual()?->abierto)
                ->requiresConfirmation()
                ->modalDescription('Ya no entra nadie más. Los que están siguen en la ruleta.')
                ->action(fn () => $this->cerrar()),
            Action::make('agregar')
                ->label('Agregar a mano')
                ->icon('heroicon-o-user-plus')
                ->color('gray')
                ->visible(fn (): bool => Sorteos::actual() !== null)
                ->modalDescription('Para quien escribió a otro número. Si el sorteo es solo para clientes, entra solo quien envió o recibió un paquete con ese celular.')
                ->modalSubmitActionLabel('Agregar')
                ->form([TextInput::make('celular')->label('Celular')->tel()->required()->maxLength(20)])
                ->action(fn (array $data) => $this->agregar((string) $data['celular'])),
            Action::make('nuevo')
                ->label('Sorteo nuevo')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->visible(fn (): bool => Sorteos::actual() !== null)
                ->requiresConfirmation()
                ->modalDescription('Empieza uno desde cero, con la ruleta vacía. Anota antes los ganadores de este: aquí ya no se ven.')
                ->action(fn () => $this->nuevo()),
        ];
    }

    public function abrir(): void
    {
        $this->revisar();
        $sorteo = Sorteos::actual() ?? SorteoModelo::create(['nombre' => 'Sorteo del ' . now()->format('d/m/Y'), 'abierto' => true]);
        $sorteo->update(['abierto' => true]);
        $entraron = Sorteos::sumarLosDeHoy($sorteo);
        Bitacora::anotar('ajustes', 'Abrió las inscripciones del sorteo', $sorteo);
        $this->listo('Inscripciones abiertas' . ($entraron > 0 ? ": ya entraron {$entraron}" : ''));
    }

    public function cerrar(): void
    {
        $this->revisar();
        $sorteo = Sorteos::actual();
        $sorteo?->update(['abierto' => false]);
        Bitacora::anotar('ajustes', 'Cerró las inscripciones del sorteo', $sorteo);
        $this->listo('Inscripciones cerradas');
    }

    public function nuevo(): void
    {
        $this->revisar();
        $sorteo = SorteoModelo::create(['nombre' => 'Sorteo del ' . now()->format('d/m/Y'), 'abierto' => false,
            'para_todos' => Sorteos::actual()?->para_todos ?? false, 'numero_completo' => Sorteos::actual()?->numero_completo ?? true]);
        Bitacora::anotar('ajustes', 'Empezó un sorteo nuevo', $sorteo);
        $this->listo('Sorteo nuevo. Abre las inscripciones cuando quieras.');
    }

    public function agregar(string $celular): void
    {
        $this->revisar();
        $telefono = Telefono::normalizar($celular);
        $sorteo = Sorteos::actual();

        if ($telefono === null || $sorteo === null) {
            Notification::make()->title('Ese celular no es válido.')->danger()->send();

            return;
        }

        match (Sorteos::sumar($sorteo, $telefono)) {
            'nuevo' => $this->listo('Agregado a la ruleta'),
            'ya_estaba' => Notification::make()->title('Ya estaba en la ruleta.')->warning()->send(),
            default => Notification::make()->title('No es cliente: no hay ningún paquete con ese celular.')->warning()->send(),
        };
    }

    public function alternarNumero(): void
    {
        $this->revisar();
        $sorteo = Sorteos::actual();
        $sorteo?->update(['numero_completo' => ! $sorteo->numero_completo]);
    }

    /** Solo clientes o cualquiera que escriba. Al abrirlo entran los que hoy recibieron «es para clientes»; al cerrarlo, los que ya están se quedan. */
    public function alternarParaTodos(): void
    {
        $this->revisar();
        $sorteo = Sorteos::actual();

        if ($sorteo === null) {
            return;
        }

        $sorteo->update(['para_todos' => ! $sorteo->para_todos]);
        $entraron = $sorteo->para_todos && $sorteo->abierto ? Sorteos::sumarLosDeHoy($sorteo) : 0;
        Bitacora::anotar('ajustes', $sorteo->para_todos ? 'Abrió el sorteo también a quienes no son clientes' : 'Dejó el sorteo solo para clientes', $sorteo);
        $this->listo($sorteo->para_todos
            ? 'Ahora participa cualquiera que escriba' . ($entraron > 0 ? ": ya entraron {$entraron}" : '')
            : 'Desde ahora entran solo clientes. Los que ya están se quedan.');
    }

    /** Quien pidió no participar. Un ganador no se quita: se anula, y queda en la lista. */
    public function quitar(int $id): void
    {
        $this->revisar();
        $participante = $this->buscar($id);

        if ($participante?->gano_at === null && $participante?->delete()) {
            Bitacora::anotar('ajustes', "Quitó de la ruleta a {$participante->nombre}");
            $this->listo('Quitado de la ruleta');
        }
    }

    /** No cumplía o no quiso el premio: el premio vuelve a sortearse y esta persona no vuelve a la ruleta. */
    public function anular(int $id): void
    {
        $this->revisar();
        $participante = $this->buscar($id);

        if ($participante?->gano_at !== null && $participante->anulado_at === null) {
            $participante->update(['anulado_at' => now()]);
            Bitacora::anotar('ajustes', "Anuló el premio «{$participante->premio}» de {$participante->nombre}", $participante);
            $this->listo('Premio anulado: puedes sortearlo de nuevo');
        }
    }

    public function avisar(int $id): void
    {
        $this->revisar();
        $participante = $this->buscar($id);

        $participante !== null && Sorteos::avisar($participante, app(CloudApi::class))
            ? $this->listo('Mensaje enviado')
            : Notification::make()->title('WhatsApp no aceptó el mensaje. Escríbele a mano.')->danger()->send();
    }

    protected function getViewData(): array
    {
        $sorteo = Sorteos::actual();

        return [
            'sorteo' => $sorteo,
            'enJuego' => $sorteo?->participantes()->enJuego()->latest('id')->get() ?? collect(),
            'ganadores' => $sorteo?->participantes()->whereNotNull('gano_at')->orderBy('gano_at')->orderBy('id')->get() ?? collect(),
        ];
    }

    private function buscar(int $id): ?SorteoParticipante
    {
        return Sorteos::actual()?->participantes()->find($id);
    }

    private function revisar(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    private function listo(string $titulo): void
    {
        Notification::make()->title($titulo)->success()->send();
    }
}
