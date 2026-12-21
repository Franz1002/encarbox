<?php

namespace App\Filament\Pages;

use App\Filament\Resources\IncidenciaResource;
use App\Filament\Resources\PackageResource;
use App\Models\Inventario as ModeloInventario;
use App\Models\InventarioLectura;
use App\Models\Package;
use App\Services\Casilleros as Mueble;
use App\Services\Inventarios;
use App\Support\CambiarCasillero;
use App\Support\Domicilio;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\MaxWidth;
use InvalidArgumentException;
use Livewire\Attributes\Url;

/**
 * Casilleros → Inventario (28 de noviembre, a pedido de Franz): se elige qué se revisa (toda la oficina, una fila o un
 * casillero), se para frente a cada casillero y se escanean sus talones uno detrás de otro, con la cámara (que queda
 * abierta) o con un lector USB. El sistema dice en el momento qué está bien, qué está en otro casillero, qué falta y
 * qué no debería estar ahí; al terminar queda el resumen. Las reglas están en App\Services\Inventarios.
 *
 * La usan administradores y caja (Permisos::CASILLEROS), como los Casilleros. Cada persona sigue su propio inventario;
 * los terminados los ven todos. Cada método revisa el permiso en el servidor, no solo escondiendo el botón.
 */
class Inventario extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $navigationLabel = 'Inventario';
    protected static ?string $navigationGroup = 'Configuración';

    protected static ?string $navigationParentItem = 'Casilleros';

    protected static ?string $title = 'Inventario';

    protected static ?string $slug = 'casilleros/inventario';

    protected static string $view = 'filament.pages.inventario';

    /** Un inventario terminado que se está mirando (el resumen). */
    #[Url(as: 'ver')]
    public ?int $ver = null;

    /** Lo que se escribe a mano o escribe un lector USB con la cámara cerrada. */
    public string $escrito = '';

    /** Lo último leído, para mostrarlo en la página: ['resultado' => …, 'mensaje' => …]. */
    public ?array $ultima = null;

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::CASILLEROS);
    }

    public function getTitle(): string
    {
        $mirando = $this->mirando();

        if ($mirando !== null) {
            return 'Inventario terminado';
        }

        $abierto = Inventarios::abierto();

        return $abierto ? 'Inventario · ' . Inventarios::queRevisa($abierto) : 'Inventario';
    }

    protected function getHeaderActions(): array
    {
        // Mirando «Todas» con varias sucursales: cada una tiene su mueble (V4, 4d); se elige una arriba
        if (\App\Services\Sucursales::deLaOficina() === null) {
            return [];
        }

        return [
            $this->empezarAction(),
            $this->terminarAction(),
            $this->descartarAction(),
        ];
    }

    // ── Empezar, terminar, descartar ──────────────────────────────────────────────────────────────

    public function empezarAction(): Action
    {
        $armados = Mueble::armados();

        return Action::make('empezar')
            ->label('Empezar inventario')
            ->icon('heroicon-o-qr-code')
            ->visible(fn (): bool => Inventarios::abierto() === null)
            ->modalHeading('Empezar inventario')
            ->modalDescription($armados
                ? 'Elige qué vas a revisar. Después te paras frente a cada casillero y escaneas los talones de lo que hay ahí.'
                : 'Todavía no se armó el mueble: el inventario es de toda la oficina. Escanea el talón de cada paquete que esté en la oficina.')
            ->modalSubmitActionLabel('Empezar')
            ->modalWidth(MaxWidth::Large)
            ->form($armados ? $this->camposEmpezar() : [])
            ->action(function (array $data): void {
                $this->exigirPermiso();

                try {
                    $alcance = Mueble::armados() ? (string) ($data['alcance'] ?? '') : Inventarios::TODO;
                    $valor = match ($alcance) {
                        Inventarios::FILA => $data['fila'] ?? null,
                        Inventarios::CASILLERO => $data['casillero'] ?? null,
                        default => null,
                    };
                    Inventarios::empezar($alcance, $valor);
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title('No se pudo empezar')->body($e->getMessage())->warning()->send();

                    return;
                }

                $this->ver = null;
                $this->ultima = null;
            });
    }

    private function camposEmpezar(): array
    {
        $filas = Inventarios::filas();
        $ultimos = Inventarios::ultimoPorFila();
        $casilleros = array_keys(Mueble::estado()['casilleros']);

        return [
            Forms\Components\ToggleButtons::make('alcance')
                ->label('Qué revisas')
                ->options(Inventarios::ALCANCES)
                ->default(Inventarios::FILA)
                ->inline()
                ->live()
                ->required()
                ->in(array_keys(Inventarios::ALCANCES))
                ->validationMessages(['required' => 'Elige qué vas a revisar.', 'in' => 'Elige una de las opciones.']),

            Forms\Components\Select::make('fila')
                ->label('Fila')
                ->options(collect($filas)->mapWithKeys(fn (string $f): array => [
                    $f => 'Fila ' . $f . ' · ' . self::haceCuanto($ultimos[$f] ?? null),
                ])->all())
                // La que hace más que no se revisa
                ->default(collect($filas)->sortBy(fn (string $f) => $ultimos[$f]?->timestamp ?? 0)->first())
                ->selectablePlaceholder(false)
                ->visible(fn (Get $get): bool => $get('alcance') === Inventarios::FILA)
                ->required(fn (Get $get): bool => $get('alcance') === Inventarios::FILA)
                ->in($filas)
                ->validationMessages(['required' => 'Elige la fila.', 'in' => 'Elige una fila del mueble.']),

            Forms\Components\Select::make('casillero')
                ->label('Casillero')
                ->options(array_combine($casilleros, $casilleros))
                ->default($casilleros[0] ?? null)
                ->selectablePlaceholder(false)
                ->visible(fn (Get $get): bool => $get('alcance') === Inventarios::CASILLERO)
                ->required(fn (Get $get): bool => $get('alcance') === Inventarios::CASILLERO)
                ->in($casilleros)
                ->validationMessages(['required' => 'Elige el casillero.', 'in' => 'Elige un casillero del mueble.']),

            Forms\Components\Placeholder::make('toda')
                ->hiddenLabel()
                ->content('Vas casillero por casillero, como en la pared. Lo que va en ruta no se cuenta: no está en la oficina.')
                ->visible(fn (Get $get): bool => $get('alcance') === Inventarios::TODO),
        ];
    }

    public function terminarAction(): Action
    {
        return Action::make('terminar')
            ->label('Terminar')
            ->color('success')
            ->icon('heroicon-o-check')
            ->visible(fn (): bool => $this->mirando() === null && Inventarios::abierto() !== null)
            ->requiresConfirmation()
            ->modalHeading('¿Terminar el inventario?')
            ->modalDescription(function (): string {
                $abierto = Inventarios::abierto();

                if ($abierto === null) {
                    return '';
                }

                $estado = Inventarios::estadoDe($abierto);
                $faltan = collect($estado['sin_revisar'])
                    ->filter(fn (string $c): bool => ($estado['casilleros'][$c]['esperados'] ?? 0) > 0)
                    ->values();

                return $faltan->isEmpty()
                    ? 'Queda guardado con lo que encontraste, lo que estaba en otro casillero y lo que falta.'
                    : 'Todavía no revisaste ' . Mueble::enLista($faltan->all()) . ': lo de ahí no se cuenta como que falta, '
                        . 'queda como «sin revisar». Lo demás queda guardado.';
            })
            ->modalSubmitActionLabel('Terminar')
            ->action(function (): void {
                $this->exigirPermiso();
                $abierto = Inventarios::abierto();

                if ($abierto === null) {
                    return;
                }

                Inventarios::terminar($abierto);
                $this->ver = (int) $abierto->getKey();
                $this->ultima = null;
            });
    }

    public function descartarAction(): Action
    {
        return Action::make('descartar')
            ->label('Descartar')
            ->visible(fn (): bool => $this->mirando() === null && Inventarios::abierto() !== null)
            ->requiresConfirmation()
            ->modalHeading('¿Descartar este inventario?')
            ->modalDescription('Se borra lo que escaneaste, como si no lo hubieras empezado. Los casilleros que corregiste quedan corregidos.')
            ->modalSubmitActionLabel('Descartar')
            ->color('gray')
            ->action(function (): void {
                $this->exigirPermiso();

                if ($abierto = Inventarios::abierto()) {
                    Inventarios::descartar($abierto);
                }

                $this->ultima = null;
            });
    }

    // ── Escanear ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Lo que leyó la cámara (o un lector USB con la cámara abierta) frente al casillero de ahora. Lo llama
     * escanear-talon.js en continuo: devuelve qué es y cómo va el casillero, y la página se dibuja de nuevo.
     */
    public function escaneado(mixed $texto = null, mixed $desdeTeclado = false): array
    {
        $this->exigirPermiso();
        $abierto = Inventarios::abierto();

        if ($abierto === null || ! is_string($texto)) {
            return ['ok' => false, 'mensaje' => 'No tienes un inventario empezado.'];
        }

        try {
            $r = Inventarios::leer($abierto, $texto, $abierto->actual, (bool) $desdeTeclado);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'mensaje' => $e->getMessage(), 'contexto' => $this->contexto($abierto)];
        }

        $this->ultima = ['resultado' => $r['resultado'], 'mensaje' => $r['mensaje']];

        return [
            'ok' => $r['resultado'] !== 'ajeno',
            'resultado' => $r['resultado'],
            'mensaje' => $r['mensaje'],
            'contexto' => $this->contexto($abierto),
        ];
    }

    /**
     * Lo escrito a mano o por un lector USB en el campo de la página. Entiende lo mismo que el buscador de Entregar
     * paquete y, además, solo el número del talón («1024» o «#1024»).
     */
    public function anotarEscrito(): void
    {
        $texto = trim($this->escrito);

        if ($texto === '') {
            return;
        }

        if (preg_match('/^#?\s*(\d{1,9})$/', $texto, $m) === 1) {
            $texto = 'REF-' . $m[1];
        }

        $r = $this->escaneado($texto, true);
        $this->escrito = '';

        if (! $r['ok']) {
            $this->ultima = ['resultado' => 'ajeno', 'mensaje' => $r['mensaje'] ?? 'Eso no es el talón de un paquete.'];
        }
    }

    /** Toca un casillero de arriba: pasa a ese. */
    public function irA(mixed $codigo = null): void
    {
        $this->exigirPermiso();
        $abierto = Inventarios::abierto();

        if ($abierto === null || ! is_string($codigo)) {
            return;
        }

        try {
            Inventarios::irA($abierto, $codigo);
        } catch (InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->warning()->send();
        }

        $this->ultima = null;
    }

    /** «Listo con B4 · seguir con B5». Devuelve el casillero nuevo, para la ventana de la cámara (que sigue abierta). */
    public function listo(): array
    {
        $this->exigirPermiso();
        $abierto = Inventarios::abierto();

        if ($abierto === null) {
            return ['terminado' => true];
        }

        try {
            $siguiente = Inventarios::listo($abierto);
        } catch (InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->warning()->send();

            return ['terminado' => true];
        }

        $this->ultima = null;

        if ($siguiente === null) {
            Notification::make()
                ->title('Revisaste todos los casilleros')
                ->body('Toca «Terminar» para guardar el inventario.')
                ->success()
                ->send();

            return ['terminado' => true];
        }

        return $this->contexto($abierto->refresh());
    }

    /** Para la ventana de la cámara: el casillero de ahora, su cuenta y el que sigue. */
    public function contexto(ModeloInventario $inventario): array
    {
        $estado = Inventarios::estadoDe($inventario);
        $actual = $estado['actual'];

        if ($actual === null) {
            return ['casillero' => null, 'cuenta' => "{$estado['encontrados']} de {$estado['esperados']} encontrados", 'siguiente' => null];
        }

        $c = $estado['casilleros'][$actual];

        return [
            'casillero' => $actual,
            'cuenta' => $c['esperados'] === 0 ? 'El sistema no espera nada aquí' : "{$c['encontrados']} de {$c['esperados']}",
            'siguiente' => $estado['siguiente'],
        ];
    }

    // ── Pasar a, anotar incidencia ────────────────────────────────────────────────────────────────

    /** «Pasar a B4»: el paquete que se encontró en otro casillero queda en el que está, como «Cambiar casillero». */
    public function pasarAction(): Action
    {
        return Action::make('pasar')
            ->modalHeading(fn (array $arguments): string => ($l = $this->lecturaParaPasar($arguments))
                ? 'Pasar a ' . $l->casillero
                : 'Pasar de casillero')
            ->modalDescription(fn (array $arguments): ?string => ($l = $this->lecturaParaPasar($arguments))
                ? Inventarios::nombre($l->paquete) . ' está en ' . $l->casillero . ', pero ' . Inventarios::decia($l->decia)
                    . '. Queda en ' . $l->casillero . ', donde está.'
                : null)
            ->modalSubmitActionLabel(fn (array $arguments): string => 'Pasar a ' . ($this->lecturaParaPasar($arguments)?->casillero ?? ''))
            ->modalWidth(MaxWidth::Medium)
            ->form([
                Forms\Components\Checkbox::make('reimprimir')
                    ->label('Reimprimir su talón')
                    ->helperText('El talón dice el casillero: pega el nuevo encima del viejo.')
                    ->default(true),
            ])
            ->mountUsing(function (Form $form, array $arguments, Action $action): void {
                $this->exigirPermiso();

                if ($this->lecturaParaPasar($arguments) === null) {
                    Notification::make()->title('Ese paquete ya no se puede pasar')->body('Ya no espera en la oficina, o ya está en ese casillero.')->warning()->send();
                    $action->cancel();
                }

                $form->fill();
            })
            ->action(function (array $data, array $arguments, Action $action): void {
                $this->exigirPermiso();
                $lectura = $this->lecturaParaPasar($arguments);

                if ($lectura === null) {
                    Notification::make()->title('Ese paquete ya no se puede pasar')->warning()->send();

                    return;
                }

                // «Cambiar casillero», con su aviso y su bitácora. Si no se pudo (el casillero no se usa), la ventana sigue
                if (! CambiarCasillero::guardar($lectura->paquete, ['casillero' => $lectura->casillero, 'reimprimir' => (bool) ($data['reimprimir'] ?? false)])) {
                    $action->halt();
                }

                Inventarios::corregido($lectura);
            });
    }

    /**
     * La lectura de «Pasar a»: de un inventario (sin terminar, el de esta persona; terminado, de cualquiera), en otro
     * casillero, con el paquete esperando todavía en la oficina y fuera del casillero donde se encontró.
     */
    private function lecturaParaPasar(array $datos): ?InventarioLectura
    {
        $lectura = InventarioLectura::query()->with(['paquete', 'inventario'])->find((int) ($datos['lectura'] ?? 0));

        if ($lectura === null || $lectura->resultado !== Inventarios::OTRO || $lectura->paquete === null || $lectura->casillero === null) {
            return null;
        }

        $inventario = $lectura->inventario;
        $esSuyo = $inventario->terminado() || (int) $inventario->hecho_por === (int) auth()->id();

        if (! $esSuyo || ! CambiarCasillero::puede($lectura->paquete) || Mueble::normalizar($lectura->paquete->ubicacion) === $lectura->casillero) {
            return null;
        }

        return $lectura;
    }

    /** «Anotar incidencia» de un paquete que falta, con los mismos campos que en Paquetes. */
    public function anotarIncidenciaAction(): Action
    {
        return Action::make('anotarIncidencia')
            ->modalHeading('Anotar incidencia')
            ->modalDescription(fn (array $arguments): ?string => ($p = $this->paqueteIncidencia($arguments)) ? $p->codigo . ' · ' . $p->destinatario_nombre : null)
            ->modalSubmitActionLabel('Anotar incidencia')
            ->modalWidth(MaxWidth::ExtraLarge)
            ->mountUsing(function (Form $form, array $arguments, Action $action): void {
                if ($this->paqueteIncidencia($arguments) === null) {
                    Notification::make()->title('Ese paquete ya no está')->warning()->send();
                    $action->cancel();
                }

                $form->fill([
                    'tipo' => 'perdido',
                    'aviso' => 'personal',
                    'descripcion' => 'No estaba en su casillero en el inventario.',
                ]);
            })
            ->form(IncidenciaResource::campos())
            ->action(function (array $data, array $arguments, Action $action): void {
                $paquete = $this->paqueteIncidencia($arguments);

                abort_if($paquete === null, 403);

                if (IncidenciaResource::anotarDesdeFormulario($paquete, $data) === null) {
                    $action->halt();
                }
            });
    }

    private function paqueteIncidencia(array $datos): ?Package
    {
        $paquete = Package::query()->deLaOficina()->find((int) ($datos['paquete'] ?? 0));

        return $paquete !== null && Permisos::puede(Permisos::CASILLEROS) && Permisos::puedeAnotarIncidencia($paquete) ? $paquete : null;
    }

    // ── La pantalla ───────────────────────────────────────────────────────────────────────────────

    /** El inventario terminado que se está mirando, si es uno de verdad. */
    private function mirando(): ?ModeloInventario
    {
        if ($this->ver === null) {
            return null;
        }

        return ModeloInventario::query()->with('hechoPor:id,name')->whereNotNull('terminado_at')->find($this->ver);
    }

    /** Vuelve a la pantalla de inicio (o al inventario sin terminar) desde un resumen. */
    public function volver(): void
    {
        $this->ver = null;
        $this->ultima = null;
    }

    protected function getViewData(): array
    {
        if (\App\Services\Sucursales::deLaOficina() === null) {
            return ['sinOficina' => true];
        }

        $mirando = $this->mirando();
        $abierto = $mirando === null ? Inventarios::abierto() : null;
        $ver = fn (ModeloInventario $i): array => [
            'id' => (int) $i->getKey(),
            'que' => Inventarios::queRevisa($i),
            'quien' => (string) $i->hechoPor?->name,
            'cuando' => self::cuando($i),
            'cuentas' => (array) (($i->resumen ?? [])['cuentas'] ?? []),
        ];

        return [
            'armados' => Mueble::armados(),
            'abierto' => $abierto,
            'estado' => $abierto ? Inventarios::estadoDe($abierto) : null,
            'empezado' => $abierto ? 'Lo empezaste el ' . Domicilio::fechaLegible($abierto->created_at) . ' a las ' . $abierto->created_at->format('H:i') : null,
            'mirando' => $mirando ? $ver($mirando) + ['resumen' => Inventarios::resumenDe($mirando)] : null,
            'ultimos' => $mirando || $abierto ? [] : Inventarios::ultimos()->map($ver)->all(),
            'porFila' => $mirando || $abierto ? [] : collect(Inventarios::ultimoPorFila())->map(fn ($f) => self::haceCuanto($f))->all(),
            'contexto' => $abierto ? $this->contexto($abierto) : null,
            'puedeAnotar' => Permisos::puede(Permisos::ANOTAR_INCIDENCIAS),
            'verPaquete' => fn (string $codigo): string => PackageResource::getUrl('index', ['tableSearch' => $codigo]),
        ];
    }

    /** «sábado 29 de noviembre, de 17:12 a 17:20» */
    public static function cuando(ModeloInventario $i): string
    {
        $fin = $i->terminado_at ?? now();
        $mismoDia = $i->created_at->isSameDay($fin);

        return Domicilio::fechaLegible($i->created_at) . ($mismoDia
            ? ', de ' . $i->created_at->format('H:i') . ' a ' . $fin->format('H:i')
            : ' a las ' . $i->created_at->format('H:i') . ' (terminado el ' . Domicilio::fechaLegible($fin) . ')');
    }

    /** «hoy», «ayer», «hace 9 días», «nunca» */
    public static function haceCuanto(mixed $fecha): string
    {
        if ($fecha === null) {
            return 'nunca';
        }

        $dias = (int) $fecha->copy()->startOfDay()->diffInDays(now()->startOfDay());

        return match (true) {
            $dias <= 0 => 'hoy',
            $dias === 1 => 'ayer',
            default => "hace {$dias} días",
        };
    }

    private function exigirPermiso(): void
    {
        abort_unless(Permisos::puede(Permisos::CASILLEROS), 403);
    }
}
