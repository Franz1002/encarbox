<?php

namespace App\Filament\Pages;

use App\Models\Impresion;
use App\Services\Avisos\AvisosImpresora;
use App\Services\Avisos\AvisosPanel;
use App\Services\ColaImpresion;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * "Impresora" (20 de noviembre, a pedido de Franz): cómo está la impresora térmica de la oficina con el sistema en el
 * hosting (App\Services\ColaImpresion). Arriba, si la PC de la oficina está conectada y desde cuándo; debajo, los cortes
 * de hoy y los tickets: los que no salieron (fallaron o vencieron), con "Volver a imprimir" y "Quitar", los que esperan
 * (con "Quitar") y los impresos de hoy. Se actualiza sola cada 10 segundos.
 *
 * Para administradores y caja (Permisos::IMPRESORA), solo con la impresión en espera encendida (IMPRESION=cola). Las
 * acciones revisan el permiso en el servidor y que el ticket siga como se veía: si otra persona ya lo volvió a imprimir
 * o lo quitó, lo dicen y no hacen nada.
 */
class Impresora extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-printer';

    protected static ?string $navigationLabel = 'Impresora';

    protected static ?string $title = 'Impresora';

    protected static ?string $slug = 'impresora';

    // Después de Casilleros
    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.impresora';

    public static function canAccess(): bool
    {
        return AvisosImpresora::puedeVer();
    }

    public function mount(): void
    {
        // Lo que esperó demasiado se ve vencido aunque la PC de la oficina no esté preguntando
        ColaImpresion::vencer();
    }

    protected function getViewData(): array
    {
        $tickets = Impresion::query()
            ->with('usuario:id,name')
            ->where(fn ($q) => $q
                ->whereIn('estado', [Impresion::PENDIENTE, Impresion::FALLIDA, Impresion::VENCIDA])
                ->orWhere(fn ($q) => $q->where('estado', Impresion::IMPRESA)->where('impresa_at', '>=', now()->startOfDay())))
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'descripcion', 'estado', 'sin_vencer', 'intentos', 'error', 'user_id', 'impresa_at', 'created_at']);

        return [
            'estado' => ColaImpresion::estado(),
            'cortes' => ColaImpresion::cortesDeHoy(),
            'noSalieron' => $tickets->whereIn('estado', [Impresion::FALLIDA, Impresion::VENCIDA])->values(),
            // Lo que espera, en el orden en que va a salir
            'enEspera' => $tickets->where('estado', Impresion::PENDIENTE)->sortBy('id')->values(),
            'impresos' => $tickets->where('estado', Impresion::IMPRESA)->values(),
            'horasDeEspera' => ColaImpresion::HORAS_DE_ESPERA,
            'diasTalones' => ColaImpresion::DIAS_DE_ESPERA_TALONES,
        ];
    }

    /** "Volver a imprimir" un ticket que falló o venció: vuelve a la fila como recién pedido. */
    public function otraVezAction(): Action
    {
        return Action::make('otraVez')
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-printer')
            ->modalHeading('¿Volver a imprimir este ticket?')
            ->modalDescription(fn (array $arguments): string => self::descripcion($arguments)
                . ' Sale por la impresora de la oficina apenas la PC lo pida.')
            ->modalSubmitActionLabel('Volver a imprimir')
            ->action(function (array $arguments): void {
                abort_unless(AvisosImpresora::puedeVer(), 403);

                if (! ColaImpresion::otraVez((int) ($arguments['impresion'] ?? 0))) {
                    self::yaCambio();

                    return;
                }

                // El aviso de la campana de ese ticket se apaga para todos
                AvisosPanel::apagarResueltos();

                Notification::make()
                    ->title('Vuelve a imprimirse')
                    ->body(ColaImpresion::oficinaConectada()
                        ? 'Sale en unos segundos por la impresora de la oficina.'
                        : 'La impresora de la oficina no está conectada: sale cuando vuelva a estarlo.')
                    ->success()
                    ->send();
            });
    }

    /** "Quitar" un ticket que espera o que no salió: ya no va a salir. */
    public function quitarAction(): Action
    {
        return Action::make('quitar')
            ->requiresConfirmation()
            ->color('danger')
            ->modalHeading('¿Quitar este ticket?')
            ->modalDescription(fn (array $arguments): string => self::descripcion($arguments)
                . ' Ya no va a salir. Si era un talón, el paquete se queda sin él: lo puedes imprimir otra vez desde Paquetes.')
            ->modalSubmitActionLabel('Quitar')
            ->action(function (array $arguments): void {
                abort_unless(AvisosImpresora::puedeVer(), 403);

                if (! ColaImpresion::quitar((int) ($arguments['impresion'] ?? 0))) {
                    self::yaCambio();

                    return;
                }

                AvisosPanel::apagarResueltos();

                Notification::make()->title('Ticket quitado')->success()->send();
            });
    }

    /** Qué es el ticket, para la ventana de confirmar ("Recibo R-01005 con 2 talones."). */
    private static function descripcion(array $arguments): string
    {
        $descripcion = Impresion::query()->whereKey((int) ($arguments['impresion'] ?? 0))->value('descripcion');

        return $descripcion ? rtrim((string) $descripcion, '.') . '.' : '';
    }

    private static function yaCambio(): void
    {
        Notification::make()
            ->title('Ese ticket ya cambió')
            ->body('Otra persona lo volvió a imprimir o lo quitó, o la impresora lo acaba de sacar. La lista ya está al día.')
            ->warning()
            ->send();
    }
}
