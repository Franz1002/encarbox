<?php

namespace App\Filament\Pages;

use App\Models\Package;
use App\Services\Casilleros;
use App\Services\ListaEntregas;
use App\Services\Sucursales;
use App\Services\TicketTermico;
use App\Services\Traslados as Servicio;
use App\Support\CodigoEscaneado;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Paquetes → Traslados (V4, paso 6, 21 de diciembre, a pedido de Franz): lo que viene en camino a esta oficina, para
 * recibirlo, y lo que esta oficina mandó y todavía no llegó. Se recibe escaneando cada talón (la cámara queda abierta,
 * como en el Inventario, o con un lector USB) o toda la lista de una vez. Las reglas están en App\Services\Traslados.
 *
 * Es de quien registra (administradores y caja) y aparece con más de una sucursal atendiendo. Cada método revisa el
 * permiso y la oficina en el servidor, no solo escondiendo el botón.
 */
class Traslados extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?string $navigationLabel = 'Traslados';

    protected static ?string $navigationParentItem = 'Paquetes';

    protected static ?int $navigationSort = 10;

    protected static ?string $title = 'Traslados';

    protected static ?string $slug = 'traslados';

    protected static string $view = 'filament.pages.traslados';

    /** Lo que se escribe a mano o escribe un lector USB con la cámara cerrada. */
    public string $escrito = '';

    /** Lo último leído: ['resultado' => ok|repetido|revisar|ajeno, 'mensaje' => …]. */
    public ?array $ultima = null;

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::REGISTRAR);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess() && Servicio::hay();
    }

    public static function getNavigationBadge(): ?string
    {
        $cuantos = Servicio::porLlegar()->count();

        return $cuantos > 0 ? (string) $cuantos : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Por llegar de otra sucursal';
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'info';
    }

    public function getSubheading(): ?string
    {
        return 'Los paquetes que viajan de una sucursal a otra. Al recibirlos se le avisa al destinatario y empieza a contar el almacenaje.';
    }

    protected function getHeaderActions(): array
    {
        return [
            // Vienen todos marcados: se quita el que no llegó y se recibe el resto de una vez
            Action::make('recibirLista')
                ->label('Recibir toda la lista')
                ->icon('heroicon-o-check-circle')
                ->visible(fn (): bool => Servicio::porLlegar()->exists())
                ->modalHeading('Recibir toda la lista')
                ->modalDescription('Quita la marca del que no llegó: sigue en camino. A los demás se les avisa por WhatsApp a sus destinatarios.')
                ->modalWidth(MaxWidth::Large)
                ->modalSubmitActionLabel('Recibir los marcados')
                ->form(fn (): array => [
                    Forms\Components\CheckboxList::make('paquetes')
                        ->hiddenLabel()
                        ->options($opciones = $this->opciones())
                        ->default(array_keys($opciones))
                        ->bulkToggleable()
                        ->required()
                        ->validationMessages(['required' => 'Marca al menos uno.']),
                ])
                ->action(function (array $data): void {
                    $this->exigirPermiso();
                    $this->avisarRecibidos(Servicio::recibir((array) ($data['paquetes'] ?? []), auth()->user()));
                }),
        ];
    }

    /** @return array<int, string> lo que está por llegar, para la lista con casillas */
    private function opciones(): array
    {
        return Servicio::porLlegar()->get(['id', 'destinatario_nombre', 'ubicacion', 'bultos'])
            ->mapWithKeys(fn (Package $p): array => [(int) $p->id => ListaEntregas::numero($p) . ' · ' . $p->destinatario_nombre
                . (filled($p->ubicacion) ? ' · ' . $p->ubicacion : '') . ((int) $p->bultos > 1 ? ' · ' . $p->bultos . ' bultos' : '')])
            ->all();
    }

    private function avisarRecibidos(Collection $recibidos): void
    {
        $this->ultima = null;

        if ($recibidos->isEmpty()) {
            Notification::make()->title('Ya no había nada por recibir')->body('Quizás otra persona los recibió recién.')->warning()->send();

            return;
        }

        Notification::make()
            ->title($recibidos->count() === 1 ? 'Se recibió 1 paquete' : 'Se recibieron ' . $recibidos->count() . ' paquetes')
            ->body(Casilleros::dondeGuardarlos($recibidos->map(fn (Package $p): array => [
                'codigo' => $p->ubicacion,
                'nombre' => (string) $p->destinatario_nombre,
            ])->all()) . '.')
            ->success()
            ->duration(20000)
            ->send();
    }

    /** «Recibir», en la fila de uno. */
    public function recibir(mixed $id = null): void
    {
        $this->exigirPermiso();
        $this->avisarRecibidos(Servicio::recibir([(int) $id], auth()->user()));
    }

    /**
     * Lo que leyó la cámara o un lector USB (public/js/escanear-talon.js, en continuo, como en el Inventario): si es de uno
     * que está por llegar, se recibe en el acto y dice en qué casillero va.
     */
    public function escaneado(mixed $texto = null, mixed $desdeTeclado = false): array
    {
        $this->exigirPermiso();
        $leido = is_string($texto) ? ($desdeTeclado ? CodigoEscaneado::leer($texto) : CodigoEscaneado::leerQr($texto)) : null;

        if ($leido === null) {
            return ['ok' => false, 'mensaje' => 'Ese QR no es de un talón de Encarbox.', 'contexto' => $this->contexto()];
        }

        $paquete = isset($leido['referencia'])
            ? Package::query()->find($leido['referencia'])
            : Package::query()->where('codigo', $leido['codigo'])->first();

        [$resultado, $mensaje] = $this->leer($paquete);
        $this->ultima = ['resultado' => $resultado, 'mensaje' => $mensaje];

        return ['ok' => true, 'resultado' => $resultado, 'mensaje' => $mensaje, 'contexto' => $this->contexto()];
    }

    /** @return array{0: string, 1: string} */
    private function leer(?Package $paquete): array
    {
        // No existe o es de otra oficina: esta persona no ve sus datos
        if ($paquete === null) {
            return ['revisar', 'Ese paquete no viene a esta sucursal. Apártalo y revisa su talón.'];
        }

        $nombre = trim((string) $paquete->destinatario_nombre);

        if ($paquete->enCamino() && ! Servicio::puedeRecibir($paquete)) {
            return ['revisar', $nombre . ': va a ' . ($paquete->sucursal?->nombre ?? 'otra sucursal') . ', se recibe allá.'];
        }

        if ($paquete->enCamino() && Servicio::recibir([$paquete->getKey()], auth()->user())->isNotEmpty()) {
            return ['ok', $nombre . ': recibido' . (filled($paquete->ubicacion) ? ', guárdalo en ' . $paquete->ubicacion : '') . '.'];
        }

        return $paquete->fresh()?->llego_at !== null
            ? ['repetido', $nombre . ': ya estaba recibido' . (filled($paquete->ubicacion) ? ', va en ' . $paquete->ubicacion : '') . '.']
            : ['revisar', $nombre . ': no estaba en camino, es de esta oficina.'];
    }

    /** Lo que dice arriba la ventana de la cámara: cuántos faltan. */
    private function contexto(): array
    {
        $faltan = Servicio::porLlegar()->count();

        return ['cuenta' => $faltan === 0 ? 'No falta ninguno' : ($faltan === 1 ? 'Falta 1' : "Faltan {$faltan}")];
    }

    /** Lo escrito a mano o por un lector USB en el campo de la página; también solo el número del talón («1024»). */
    public function anotarEscrito(): void
    {
        $texto = trim($this->escrito);

        if ($texto === '') {
            return;
        }

        $r = $this->escaneado(preg_match('/^#?\s*(\d{1,9})$/', $texto, $m) === 1 ? 'REF-' . $m[1] : $texto, true);
        $this->escrito = '';

        if (! $r['ok']) {
            $this->ultima = ['resultado' => 'ajeno', 'mensaje' => 'Eso no es el talón de un paquete.'];
        }
    }

    /** «Se queda aquí»: al final no viaja (Traslados::quedarse). */
    public function quedarseAction(): Action
    {
        $paquete = fn (array $arguments): ?Package => Package::query()->find((int) ($arguments['paquete'] ?? 0));

        return Action::make('quedarse')
            ->label('Ya no viaja')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => ($p = $paquete($arguments)) !== null
                ? $p->codigo . ' se queda en ' . ($p->sucursalOrigen?->nombre ?? 'esta oficina') : 'Ya no viaja')
            ->modalDescription(fn (array $arguments): string => 'Para cuando se marcó por error o el cliente cambió de idea antes de que saliera. Se le busca un casillero de aquí y sale su talón nuevo. '
                . ($paquete($arguments)?->salio_at !== null
                    ? 'Al destinatario no se le avisa otra vez: ya tuvo su aviso de aquí.'
                    : 'Al destinatario se le avisa que ya puede recogerlo.')
                . ' Si el remitente pagó y elegiste la caja de la otra sucursal, ese pago sigue allá.')
            ->modalSubmitActionLabel('Se queda aquí')
            ->action(function (array $arguments) use ($paquete): void {
                $this->exigirPermiso();
                $p = $paquete($arguments);

                try {
                    $casillero = $p !== null ? Servicio::quedarse($p, auth()->user()) : throw new InvalidArgumentException('Este paquete ya no está en camino.');
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title('No se pudo')->body($e->getMessage())->warning()->send();

                    return;
                }

                $texto = ($casillero !== null ? "Guárdalo en {$casillero}. " : '') . self::imprimirTalon($p);

                Notification::make()->title($p->codigo . ' ya no viaja')->body($texto)->success()->duration(15000)->send();
            });
    }

    /** Su talón cambió (la sucursal y el casillero): sale el nuevo, y qué hacer con él. */
    public static function imprimirTalon(Package $paquete): string
    {
        if (! config('encarbox.imprimir_al_registrar')) {
            return 'Corrige la sucursal y el casillero en su talón.';
        }

        try {
            TicketTermico::imprimir(collect([$paquete->fresh()]), conTalones: true, conRecibo: false);

            return 'Su talón nuevo va a la impresora: pégalo encima del viejo.';
        } catch (\Throwable $e) {
            report($e);

            return 'No se pudo imprimir su talón nuevo: usa «Reimprimir».';
        }
    }

    /** Las filas de una lista, ya en palabras. */
    private function filas(Collection $paquetes): array
    {
        return $paquetes->map(fn (Package $p): array => [
            'id' => (int) $p->id,
            'titulo' => ListaEntregas::numero($p) . ' · ' . trim((string) $p->destinatario_nombre) . (filled($p->ubicacion) ? ' · ' . $p->ubicacion : ''),
            'detalle' => implode(' · ', array_filter([
                ($p->sucursalOrigen?->nombre ?? 'Otra sucursal') . ' → ' . ($p->sucursal?->nombre ?? 'otra sucursal'),
                'salió ' . match (true) {
                    ($salio = $p->salio_at ?? $p->created_at)->isToday() => 'hoy, ' . $salio->format('H:i'),
                    $salio->isYesterday() => 'ayer',
                    default => 'el ' . \App\Support\Domicilio::fechaLegible($salio),
                },
                'de ' . trim((string) $p->remitente_nombre),
                (int) $p->bultos > 1 ? $p->bultos . ' bultos' : null,
                $p->fragil ? 'Frágil' : null,
            ])),
            'recibir' => Servicio::puedeRecibir($p),
            'quedarse' => Servicio::puedeQuedarse($p),
        ])->all();
    }

    protected function getViewData(): array
    {
        $con = ['sucursal:id,nombre', 'sucursalOrigen:id,nombre'];
        $oficina = Sucursales::filtro();

        return [
            'porLlegar' => $this->filas(Servicio::porLlegar()->with($con)->get()),
            'enviados' => $oficina !== null ? $this->filas(Servicio::enviados()->with($con)->get()) : [],
            'aqui' => $oficina !== null ? Sucursales::nombreDe($oficina) : null,
            'contexto' => $this->contexto(),
        ];
    }

    private function exigirPermiso(): void
    {
        abort_unless(static::canAccess(), 403);
    }
}
