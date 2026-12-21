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
    protected static ?string $navigationGroup = 'Configuración';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Impresora';

    protected static ?string $slug = 'impresora';

    // Después de Casilleros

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
        $hoy = now()->startOfDay();
        $columnas = ['id', 'descripcion', 'estado', 'sin_vencer', 'intentos', 'error', 'user_id', 'impresa_at', 'otra_vez_at', 'otra_vez_por', 'quitada_por', 'created_at', 'updated_at'];
        $con = ['usuario:id,name', 'otraVezPor:id,name', 'quitadaPor:id,name'];

        // Lo que pide atención (espera o no salió), aparte de lo de hoy: muchos tickets nuevos no lo tapan
        $pendientes = Impresion::query()->with($con)
            ->whereIn('estado', [Impresion::PENDIENTE, ...Impresion::NO_SALIERON])
            ->orderBy('id')
            ->limit(500)
            ->get($columnas);
        $tickets = Impresion::query()->with($con)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('estado', Impresion::IMPRESA)->where('impresa_at', '>=', $hoy))
                ->orWhere(fn ($q) => $q->where('estado', Impresion::QUITADA)->where('updated_at', '>=', $hoy)))
            ->orderByDesc('id')
            ->limit(200)
            ->get($columnas);

        return [
            'estado' => ColaImpresion::estado(),
            // El color de la conexión, sin los tickets (esos tienen su lista)
            'color' => AvisosImpresora::colorDeConexion(),
            'caida' => AvisosImpresora::caida(),
            'conectada' => ColaImpresion::oficinaConectada(),
            'laPc' => ColaImpresion::laPc(),
            // Lo que Windows ve en la impresora con la PC conectada: la cola trabada, sin conexión, sin papel…
            'windows' => ColaImpresion::problemaDeWindows(),
            'cortes' => ColaImpresion::cortesDeHoy(),
            'diasAnteriores' => ColaImpresion::cortesDeDiasAnteriores(),
            'noSalieron' => $pendientes->whereIn('estado', Impresion::NO_SALIERON)->sortByDesc('id')->values(),
            // Lo que espera, en el orden en que va a salir
            'enEspera' => $pendientes->where('estado', Impresion::PENDIENTE)->values(),
            'enviados' => $tickets->where('estado', Impresion::IMPRESA)->sortByDesc('impresa_at')->values(),
            'quitados' => $tickets->where('estado', Impresion::QUITADA)->sortByDesc('updated_at')->values(),
            'horasDeEspera' => ColaImpresion::HORAS_DE_ESPERA,
            'diasTalones' => ColaImpresion::DIAS_DE_ESPERA_TALONES,
            'listaSinInternet' => \App\Services\Contingencia::ultimaBajada(),
        ];
    }

    /** "Volver a imprimir" un ticket que falló o venció: vuelve a la fila como recién pedido. */
    public function otraVezAction(): Action
    {
        return Action::make('otraVez')
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-printer')
            ->modalHeading('¿Volver a imprimir este ticket?')
            ->modalDescription(function (array $arguments): string {
                $impresion = self::ticket($arguments);

                if ($impresion === null) {
                    return '';
                }

                // Salen los mismos bytes de entonces: un talón dice el casillero de ese momento
                return self::descripcion($impresion) . ' Sale tal como se armó ' . ColaImpresion::cuando($impresion->created_at)
                    . ($impresion->sin_vencer ? ': si algún paquete cambió de casillero desde entonces, mejor usa «Reimprimir» en Paquetes, que lo arma de nuevo.' : '.');
            })
            ->modalSubmitActionLabel('Volver a imprimir')
            ->action(function (array $arguments): void {
                abort_unless(AvisosImpresora::puedeVer(), 403);

                // Con lo que la persona vio: si otra lo cambió mientras tanto, no se hace (y se dice qué pasó)
                if (! ColaImpresion::otraVez((int) ($arguments['impresion'] ?? 0), self::mostrado($arguments))) {
                    self::yaCambio((int) ($arguments['impresion'] ?? 0));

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
            ->modalDescription(function (array $arguments): string {
                $impresion = self::ticket($arguments);

                if ($impresion === null) {
                    return '';
                }

                return self::descripcion($impresion) . ' Ya no va a salir.'
                    // Lo que lleva talones: los paquetes se quedan sin el número para encontrarlos en el casillero
                    . ($impresion->sin_vencer ? ' Sus talones tampoco: esos paquetes se quedan sin talón. Quítalo solo si ya los imprimiste de otra forma.' : '')
                    . ($impresion->estado === Impresion::PENDIENTE && ColaImpresion::oficinaConectada() ? ' La impresora está conectada: puede que ya esté saliendo.' : '');
            })
            ->modalSubmitActionLabel('Quitar')
            ->action(function (array $arguments): void {
                abort_unless(AvisosImpresora::puedeVer(), 403);

                if (! ColaImpresion::quitar((int) ($arguments['impresion'] ?? 0), self::mostrado($arguments))) {
                    self::yaCambio((int) ($arguments['impresion'] ?? 0));

                    return;
                }

                AvisosPanel::apagarResueltos();

                Notification::make()->title('Ticket quitado')->success()->send();
            });
    }

    private static function ticket(array $arguments): ?Impresion
    {
        return Impresion::query()->find((int) ($arguments['impresion'] ?? 0), ['id', 'descripcion', 'estado', 'sin_vencer', 'created_at']);
    }

    /** Qué es el ticket, para la ventana de confirmar ("Recibo R-01005 con 2 talones."). */
    private static function descripcion(Impresion $impresion): string
    {
        return rtrim((string) $impresion->descripcion, '.') . '.';
    }

    /** El estado que la persona vio al tocar el botón (lo manda la vista); sin él, cualquiera de los permitidos. */
    private static function mostrado(array $arguments): ?string
    {
        $estado = $arguments['estado'] ?? null;

        return is_string($estado) && $estado !== '' ? $estado : null;
    }

    /** El ticket ya no estaba como se veía: qué pasó, con lo que guarda su fila (quién y cuándo). */
    private static function yaCambio(int $id): void
    {
        $ticket = Impresion::query()->with(['otraVezPor:id,name', 'quitadaPor:id,name'])->find($id);
        $quien = fn ($usuario): ?string => $usuario?->name ? Casilleros::nombreCorto((string) $usuario->name) : null;

        $que = match (true) {
            $ticket === null => 'Ya no está: se borró.',
            $ticket->estado === Impresion::IMPRESA => 'Se envió a la impresora a las ' . $ticket->impresa_at?->format('H:i') . '.',
            $ticket->estado === Impresion::QUITADA => ($quien($ticket->quitadaPor) ? $quien($ticket->quitadaPor) . ' lo quitó' : 'Se quitó')
                . ' a las ' . $ticket->updated_at?->format('H:i') . '.',
            $ticket->estado === Impresion::PENDIENTE && $ticket->otra_vez_at !== null => ($quien($ticket->otraVezPor) ? $quien($ticket->otraVezPor) . ' lo volvió a imprimir' : 'Se volvió a imprimir')
                . ' a las ' . $ticket->otra_vez_at->format('H:i') . '.',
            default => 'Cambió mientras tanto.',
        };

        Notification::make()
            ->title('Ese ticket ya cambió')
            ->body($que . ' La lista ya está al día.')
            ->warning()
            ->send();
    }
}
