<?php

namespace App\Filament\Pages;

use App\Models\Casillero;
use App\Models\Package;
use App\Services\Casilleros as Mueble;
use App\Services\CobroDomicilio;
use App\Support\CambiarCasillero;
use App\Support\Domicilio;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Actions\StaticAction;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * "Casilleros" (19 de noviembre, a pedido de Franz): el mueble de la oficina como está en la pared, con cuántos
 * lugares tiene ocupados cada casillero (App\Services\Casilleros), los otros lugares (PISO) y lo que espera con un
 * casillero escrito a mano que no es del mueble. Tocar un casillero muestra lo que tiene, con "Está lleno" o "Tiene
 * lugar" y "Cambiar casillero" para cada paquete. Arriba, un buscador resalta dónde está un paquete.
 *
 * La usan administradores y caja (lo de todos los días). Armar el mueble, cambiarlo, sus ajustes y lo de cada
 * casillero (sus lugares, "No usar") son solo de los administradores: cambian casi nunca y un error desordena todo
 * el reparto. Cada método lo revisa en el servidor, no solo escondiendo el botón.
 */
class Casilleros extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?string $navigationLabel = 'Casilleros';
    protected static ?string $navigationGroup = 'Configuración';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Casilleros';

    protected static ?string $slug = 'casilleros';

    // Después de Paquetes y Vendedores (que no tienen orden) y antes de Incidencias

    protected static string $view = 'filament.pages.casilleros';

    /** Lo que se busca: número de paquete, talón (#1024), nombre o casillero. */
    public string $buscar = '';

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::CASILLEROS);
    }

    /** Con cuántos casilleros con lugar (o menos) el menú empieza a avisar. */
    public const POCOS = 10;

    /**
     * El número del menú cuando quedan pocos casilleros con lugar (lo eligió Franz el 19 de noviembre): en ámbar con
     * 10 o menos, en rojo sin ninguno. Con más, nada. Se calcula al cargar cada página, como los demás números del menú.
     */
    public static function getNavigationBadge(): ?string
    {
        self::$conLugar = Permisos::puede(Permisos::CASILLEROS) && Mueble::armados()
            ? collect(Mueble::estado()['casilleros'])
                ->where('tipo', Casillero::CASILLERO)
                ->where('activo', true)
                ->where('lleno', false)
                ->count()
            : null;

        return self::$conLugar !== null && self::$conLugar <= self::POCOS ? (string) self::$conLugar : null;
    }

    // Filament pide el color y el aviso enseguida del número, al armar el menú: usan la misma cuenta
    public static function getNavigationBadgeColor(): ?string
    {
        return self::$conLugar === 0 ? 'danger' : 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return match (self::$conLugar) {
            null => null,
            0 => 'No queda ningún casillero con lugar',
            1 => 'Queda 1 casillero con lugar',
            default => 'Quedan ' . self::$conLugar . ' casilleros con lugar',
        };
    }

    /** Los casilleros que se usan y tienen lugar, de getNavigationBadge(); null sin el mueble armado. */
    private static ?int $conLugar = null;

    protected function getHeaderActions(): array
    {
        // Mirando «Todas» con varias sucursales: cada una tiene su mueble (V4, 4d); se elige una arriba
        if (\App\Services\Sucursales::deLaOficina() === null) {
            return [];
        }

        return [
            Action::make('etiquetas')
                ->label('Etiquetas')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->url(fn (): string => route('filament.admin.casilleros.etiquetas'))
                ->openUrlInNewTab(),
            $this->ajustesAction(),
            $this->armarAction(),
        ];
    }

    // ── Lo de todos los días ──────────────────────────────────────────────────────────────────────

    /** "Está lleno", desde un casillero de la pantalla. */
    public function marcarLleno(string $codigo): void
    {
        if (! Permisos::puede(Permisos::CASILLEROS)) {
            $this->sinPermiso();

            return;
        }

        $codigo = (string) Mueble::normalizar($codigo);

        if (Mueble::marcarLleno($codigo)) {
            Notification::make()
                ->title("{$codigo} quedó lleno")
                ->body(Mueble::cuandoSeQuita((bool) (Mueble::estado()['casilleros'][$codigo]['marcado_sin_paquetes'] ?? false)))
                ->success()
                ->send();
        }

        $this->unmountAction();
    }

    /** "Tiene lugar": quita la marca de lleno. */
    public function tieneLugar(string $codigo): void
    {
        if (! Permisos::puede(Permisos::CASILLEROS)) {
            $this->sinPermiso();

            return;
        }

        $codigo = (string) Mueble::normalizar($codigo);

        if (Mueble::tieneLugar($codigo)) {
            Notification::make()->title("{$codigo} vuelve a tener lugar")->success()->send();
        }

        $this->unmountAction();
    }

    /** Lo que tiene un casillero (se abre al tocarlo) y, para un administrador, sus lugares y "No usar". */
    public function verCasilleroAction(): Action
    {
        return Action::make('verCasillero')
            ->modalHeading(fn (array $arguments): string => $this->casilleroDe($arguments)?->esOtroLugar() ? (string) ($arguments['codigo'] ?? '') : 'Casillero ' . ($arguments['codigo'] ?? ''))
            ->modalWidth(MaxWidth::Large)
            ->modalContent(fn (array $arguments): \Illuminate\Contracts\View\View => view('filament.casilleros.casillero', $this->detalle((string) ($arguments['codigo'] ?? ''))))
            // Sin formulario (caja lo mira sin cambiarlo), Filament no da uno: $form llega vacío
            ->mountUsing(function (?Form $form, array $arguments, Action $action): void {
                $casillero = $this->casilleroDe($arguments);

                if ($casillero === null) {
                    Notification::make()->title('Ese casillero ya no está')->warning()->send();
                    $action->cancel();
                }

                $form?->fill(['lugares' => $casillero?->lugares, 'activo' => (bool) ($casillero?->activo ?? true)]);
            })
            ->form(fn (array $arguments): array => Permisos::puede(Permisos::ARMAR_CASILLEROS) ? [
                Forms\Components\TextInput::make('lugares')
                    ->label('Lugares de este casillero')
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(Mueble::MAX_LUGARES)
                    ->placeholder(Mueble::config()['lugares'] . ' (los de todos)')
                    ->helperText('Vacío: los de todos. Uno más chico o más grande, sus lugares.')
                    ->visible(fn (): bool => ! $this->casilleroDe($arguments)?->esOtroLugar())
                    ->validationMessages(['numeric' => 'Escribe un número.', 'min' => 'Al menos 1 lugar.', 'max' => 'Como mucho ' . Mueble::MAX_LUGARES . ' lugares.']),
                Forms\Components\Toggle::make('activo')
                    ->label('Se usa')
                    ->helperText('Apagado («No usar»): el registro no lo elige. Para uno roto o apartado.'),
            ] : [])
            ->modalSubmitAction(fn (StaticAction $action): StaticAction|false => Permisos::puede(Permisos::ARMAR_CASILLEROS) ? $action->label('Guardar') : false)
            ->modalCancelActionLabel('Cerrar')
            ->action(function (array $data, array $arguments, Action $action): void {
                abort_unless(Permisos::puede(Permisos::ARMAR_CASILLEROS), 403);
                $casillero = $this->casilleroDe($arguments);
                abort_if($casillero === null, 404);

                try {
                    Mueble::ajustarCasillero(
                        $casillero->codigo,
                        filled($data['lugares'] ?? null) ? (int) $data['lugares'] : null,
                        (bool) ($data['activo'] ?? true),
                    );
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title('No se guardó')->body($e->getMessage())->warning()->send();
                    $action->halt();

                    return;
                }

                Notification::make()->title("{$casillero->codigo} guardado")->success()->send();
            });
    }

    /** "Cambiar casillero" de un paquete, desde lo que tiene un casillero o desde "Fuera de los casilleros". */
    public function cambiarCasilleroAction(): Action
    {
        return Action::make('cambiarCasillero')
            ->modalHeading('Cambiar casillero')
            ->modalDescription(fn (array $arguments): ?string => ($p = $this->paqueteDe($arguments)) ? $p->codigo . ' · ' . $p->destinatario_nombre : null)
            ->modalWidth(MaxWidth::Medium)
            ->mountUsing(function (?Form $form, array $arguments, Action $action): void {
                if ($this->paqueteDe($arguments) === null) {
                    Notification::make()->title('Ese paquete ya no espera en la oficina')->warning()->send();
                    $action->cancel();
                }

                $form?->fill();
            })
            ->form(fn (array $arguments): array => ($p = $this->paqueteDe($arguments)) ? CambiarCasillero::campos($p) : [])
            ->modalSubmitActionLabel('Guardar')
            ->action(function (array $data, array $arguments, Action $action): void {
                // Otra vez: el paquete de la ventana se puede cambiar con la ventana abierta, armando el pedido a mano
                $paquete = $this->paqueteDe($arguments);
                abort_if($paquete === null, 403);

                if (! CambiarCasillero::guardar($paquete, $data)) {
                    $action->halt();
                }
            });
    }

    // ── Solo administradores ──────────────────────────────────────────────────────────────────────

    /** "Armar los casilleros" la primera vez; después, "Cambiar el mueble". Con lo que va a pasar, antes de confirmar. */
    public function armarAction(): Action
    {
        $primeraVez = ! Mueble::armados();

        return Action::make('armar')
            ->label($primeraVez ? 'Armar los casilleros' : 'Cambiar el mueble')
            ->icon('heroicon-o-wrench-screwdriver')
            ->color($primeraVez ? 'primary' : 'gray')
            ->visible(fn (): bool => Permisos::puede(Permisos::ARMAR_CASILLEROS))
            ->modalHeading($primeraVez ? 'Armar los casilleros' : 'Cambiar el mueble')
            ->modalDescription($primeraVez
                ? 'Ármalo con las etiquetas ya pegadas (las imprime «Etiquetas», arriba): desde ahí, al registrar, el sistema elige el casillero solo. Si cambias las filas, las columnas o los otros lugares, imprímelas de nuevo después de armar.'
                : 'Para sumar o quitar filas, columnas u otros lugares, o cambiar su orden. Un casillero con paquetes no se quita.')
            ->modalWidth(MaxWidth::Large)
            ->fillForm(function (): array {
                $forma = Mueble::forma();

                return [
                    'filas' => implode(' ', $forma['filas']),
                    'columnas' => $forma['columnas'],
                    'otros' => implode(', ', $forma['otros']),
                    'lugares' => Mueble::config()['lugares'],
                ];
            })
            ->form([
                Forms\Components\TextInput::make('filas')
                    ->label('Filas')
                    ->helperText('Las letras de las filas, como en el mueble: A B C D E F G')
                    ->required()
                    ->live(onBlur: true)
                    ->validationMessages(['required' => 'Escribe las letras de las filas.']),
                Forms\Components\TextInput::make('columnas')
                    ->label('Columnas')
                    ->helperText('Cuántas columnas tiene cada fila: 13 son de la 1 a la 13.')
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(Mueble::MAX_COLUMNAS)
                    ->required()
                    ->live(onBlur: true)
                    ->validationMessages(['required' => 'Escribe cuántas columnas.', 'numeric' => 'Escribe un número.', 'min' => 'Al menos 1 columna.', 'max' => 'Como mucho ' . Mueble::MAX_COLUMNAS . ' columnas.']),
                Forms\Components\TextInput::make('otros')
                    ->label('Otros lugares')
                    ->helperText('Para lo que no entra en ningún casillero. Separados por coma: PISO, MESA')
                    ->required()
                    ->live(onBlur: true)
                    ->validationMessages(['required' => 'Hace falta al menos uno, por ejemplo PISO.']),
                Forms\Components\TextInput::make('lugares')
                    ->label('Lugares por casillero')
                    ->helperText('Cuántos paquetes chicos (Bs 3) entran en un casillero. Un contenedor (Bs 5) ocupa 2.')
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(Mueble::MAX_LUGARES)
                    ->required()
                    ->visible($primeraVez)
                    ->validationMessages(['required' => 'Escribe cuántos lugares.', 'numeric' => 'Escribe un número.', 'min' => 'Al menos 1 lugar.', 'max' => 'Como mucho ' . Mueble::MAX_LUGARES . ' lugares.']),
                Forms\Components\Placeholder::make('previa')
                    ->label('Lo que va a pasar')
                    ->content(fn (Get $get): HtmlString => $this->textoVistaPrevia($get)),
            ])
            ->modalSubmitActionLabel($primeraVez ? 'Armar los casilleros' : 'Guardar el mueble')
            ->action(function (array $data, Action $action) use ($primeraVez): void {
                abort_unless(Permisos::puede(Permisos::ARMAR_CASILLEROS), 403);

                try {
                    $hecho = Mueble::armar($data);
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title('No se armó')->body($e->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                if ($primeraVez && filled($data['lugares'] ?? null)) {
                    Mueble::guardarConfig(['lugares' => (int) $data['lugares']]);
                }

                if ($hecho['igual'] ?? false) {
                    Notification::make()->title('El mueble quedó igual')->info()->send();

                    return;
                }

                $nuevos = array_values(array_filter($hecho['crear'], fn (string $c): bool => Mueble::esCodigoDeCasillero($c)));
                $otrosNuevos = array_values(array_diff($hecho['crear'], $nuevos));

                Notification::make()
                    ->title($primeraVez ? 'Casilleros armados' : 'Mueble guardado')
                    ->body(collect([
                        $hecho['crear'] !== [] ? 'Se sumaron ' . Mueble::enLista(array_filter([
                            $nuevos !== [] ? self::cuantos(count($nuevos), 'casillero', 'casilleros') : null,
                            ...$otrosNuevos,
                        ])) . '.' : null,
                        $hecho['quitar'] !== [] ? 'Se quitaron: ' . implode(', ', $hecho['quitar']) . '.' : null,
                        $hecho['reconocidos'] !== [] ? self::cuantos(count($hecho['reconocidos']), 'paquete tenía el casillero escrito de otra forma y ya quedó bien', 'paquetes tenían el casillero escrito de otra forma y ya quedaron bien') . '.' : null,
                        $hecho['fuera'] !== [] ? (count($hecho['fuera']) === 1
                            ? '1 paquete quedó fuera de los casilleros: cámbialo de casillero (está abajo, en «Fuera de los casilleros»).'
                            : count($hecho['fuera']) . ' paquetes quedaron fuera de los casilleros: cámbialos de casillero (están abajo, en «Fuera de los casilleros»).') : null,
                        $primeraVez ? 'Desde ahora, al registrar, el casillero es automático.' : null,
                    ])->filter()->implode(' '))
                    ->success()
                    ->persistent()
                    ->send();

                // Los botones de arriba cambian ("Cambiar el mueble", "Ajustes", "Etiquetas")
                $this->redirect(static::getUrl());
            });
    }

    /** Los ajustes del reparto: el automático, los lugares, el orden de llenado y cuánto ocupa cada tarifa. */
    public function ajustesAction(): Action
    {
        return Action::make('ajustes')
            ->label('Ajustes')
            ->icon('heroicon-o-adjustments-horizontal')
            ->color('gray')
            ->visible(fn (): bool => Permisos::puede(Permisos::ARMAR_CASILLEROS) && Mueble::armados())
            ->modalHeading('Ajustes de los casilleros')
            ->modalWidth(MaxWidth::Large)
            ->fillForm(function (): array {
                $config = Mueble::config();
                [$chico, $contenedor] = $config['tarifas'] + [[], []];

                return [
                    'encendido' => $config['encendido'],
                    'lugares' => $config['lugares'],
                    'orden_filas' => implode(' ', $config['orden_filas']),
                    'columnas_desde' => $config['columnas_desde'],
                    'chico_hasta' => $chico['hasta'] ?? 3,
                    'chico_lugares' => $chico['lugares'] ?? 1,
                    'contenedor_hasta' => $contenedor['hasta'] ?? 5,
                    'contenedor_lugares' => $contenedor['lugares'] ?? 2,
                ];
            })
            ->form([
                Forms\Components\Toggle::make('encendido')
                    ->label('Casillero automático al registrar')
                    ->helperText('Apagado, el registro vuelve al casillero escrito a mano.'),
                Forms\Components\TextInput::make('lugares')
                    ->label('Lugares por casillero')
                    ->helperText('Cuántos paquetes chicos entran. Un casillero puede tener los suyos (tócalo en el mueble).')
                    ->numeric()->minValue(1)->maxValue(Mueble::MAX_LUGARES)->required()
                    ->validationMessages(['required' => 'Escribe cuántos lugares.', 'numeric' => 'Escribe un número.', 'min' => 'Al menos 1 lugar.', 'max' => 'Como mucho ' . Mueble::MAX_LUGARES . ' lugares.']),
                Forms\Components\TextInput::make('orden_filas')
                    ->label('Orden de llenado de las filas')
                    ->helperText('Primero las que están a la altura de la mano. Por ejemplo: C D E B F A G'),
                Forms\Components\Radio::make('columnas_desde')
                    ->label('En cada fila, empezar por la columna')
                    ->options(['inicio' => 'La 1', 'fin' => 'La última'])
                    // Las opciones en una línea y la pregunta arriba: al lado, partida en dos, se leía mal
                    ->inline()
                    ->inlineLabel(false)
                    ->required()
                    ->in(['inicio', 'fin'])
                    ->validationMessages(['required' => 'Elige por dónde empezar.', 'in' => 'Elige por dónde empezar.']),
                Forms\Components\Fieldset::make('Cuánto ocupa cada paquete, por su tarifa')
                    ->schema([
                        Forms\Components\TextInput::make('chico_hasta')->label('Chico: hasta')->prefix('Bs')->numeric()->minValue(0)->required()
                            ->validationMessages(['required' => 'Escribe hasta qué precio es chico.', 'numeric' => 'Escribe un número.', 'min' => 'No puede ser negativo.']),
                        Forms\Components\TextInput::make('chico_lugares')->label('Chico: ocupa (lugares)')->numeric()->minValue(1)->maxValue(Mueble::MAX_LUGARES)->required()
                            ->validationMessages(['required' => 'Escribe cuántos lugares ocupa.', 'numeric' => 'Escribe un número.', 'min' => 'Al menos 1 lugar.', 'max' => 'Como mucho ' . Mueble::MAX_LUGARES . ' lugares.']),
                        Forms\Components\TextInput::make('contenedor_hasta')->label('Contenedor: hasta')->prefix('Bs')->numeric()->minValue(0)->required()
                            ->validationMessages(['required' => 'Escribe hasta qué precio es un contenedor.', 'numeric' => 'Escribe un número.', 'min' => 'No puede ser negativo.']),
                        Forms\Components\TextInput::make('contenedor_lugares')->label('Contenedor: ocupa (lugares)')->numeric()->minValue(1)->maxValue(Mueble::MAX_LUGARES)->required()
                            ->validationMessages(['required' => 'Escribe cuántos lugares ocupa.', 'numeric' => 'Escribe un número.', 'min' => 'Al menos 1 lugar.', 'max' => 'Como mucho ' . Mueble::MAX_LUGARES . ' lugares.']),
                        Forms\Components\Placeholder::make('voluminoso')
                            ->hiddenLabel()
                            ->content('Lo que paga más (voluminoso) ocupa el casillero entero: va a uno vacío o, si no queda, a un otro lugar. Con varios bultos cuenta lo que sea más: los bultos o su tamaño.')
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ])
            ->modalSubmitActionLabel('Guardar')
            ->action(function (array $data, Action $action): void {
                abort_unless(Permisos::puede(Permisos::ARMAR_CASILLEROS), 403);

                $problema = match (true) {
                    (float) $data['chico_hasta'] >= (float) $data['contenedor_hasta'] => 'Lo chico tiene que costar menos que un contenedor',
                    (int) $data['chico_lugares'] > (int) $data['contenedor_lugares'] => 'Lo chico no puede ocupar más lugares que un contenedor',
                    (int) $data['contenedor_lugares'] > (int) $data['lugares'] => 'Un contenedor no puede ocupar más lugares que un casillero',
                    default => null,
                };

                if ($problema !== null) {
                    Notification::make()->title($problema)->warning()->send();
                    $action->halt();

                    return;
                }

                $orden = Mueble::letras($data['orden_filas'] ?? '');
                $filas = Mueble::forma()['filas'];

                Mueble::guardarConfig([
                    'encendido' => (bool) $data['encendido'],
                    'lugares' => (int) $data['lugares'],
                    // Las filas que no se nombraron van al final, en su orden
                    'orden_filas' => [...array_values(array_intersect($orden, $filas)), ...array_values(array_diff($filas, $orden))],
                    'columnas_desde' => $data['columnas_desde'],
                    'tarifas' => [
                        ['hasta' => (float) $data['chico_hasta'], 'lugares' => (int) $data['chico_lugares']],
                        ['hasta' => (float) $data['contenedor_hasta'], 'lugares' => (int) $data['contenedor_lugares']],
                    ],
                ]);

                Notification::make()->title('Ajustes guardados')->success()->send();
            });
    }

    // ── Lo que muestra ────────────────────────────────────────────────────────────────────────────

    protected function getViewData(): array
    {
        if (\App\Services\Sucursales::deLaOficina() === null) {
            return ['sinOficina' => true];
        }

        $config = Mueble::config();
        $estado = Mueble::estado($config);
        $casilleros = collect($estado['casilleros']);
        $delMueble = $casilleros->where('tipo', Casillero::CASILLERO);
        $activos = $delMueble->where('activo', true);

        // Para el mueble, como está en la pared: las filas en orden alfabético y sus columnas de la 1 en adelante. Cada
        // casillero con su estado en una palabra (no solo el color)
        $filas = $delMueble->groupBy('fila')->sortKeys()
            ->map(fn ($deLaFila) => $deLaFila->sortBy('columna')
                ->map(fn (array $c): array => $c + array_combine(['clase', 'palabra'], self::enPalabras($c)))
                ->values()->all())
            ->all();

        $encontrados = $this->encontrados($estado['casilleros']);

        return [
            'armados' => $delMueble->isNotEmpty(),
            'puedeArmar' => Permisos::puede(Permisos::ARMAR_CASILLEROS),
            'config' => $config,
            'filas' => $filas,
            'otros' => $casilleros->where('tipo', Casillero::OTRO)->values()->all(),
            'fuera' => Package::query()->deLaOficina()->whereIn('id', array_column($estado['fuera'], 'id'))->orderBy('id')->get(['id', 'codigo', 'ubicacion', 'destinatario_nombre', 'created_at']),
            'resumen' => [
                'conLugar' => $activos->where('lleno', false)->count(),
                'libres' => $activos->where('lleno', false)->sum(fn (array $c): int => max(0, (int) $c['capacidad'] - (int) $c['usados'])),
                'lugares' => $activos->sum('capacidad'),
                'aMano' => $delMueble->where('marcado', true)->count(),
                'enRuta' => $casilleros->sum(fn (array $c): int => count($c['en_ruta'])),
                'porLlegar' => $casilleros->sum(fn (array $c): int => count($c['por_llegar'])),
                'sinUsar' => $delMueble->where('activo', false)->count(),
            ],
            'encontrados' => $encontrados,
            'resaltados' => $resaltados = array_values(array_unique(array_filter(array_column($encontrados, 'casillero')))),
            // En el celular se ve una fila a la vez: la de lo primero que se encontró, y las demás con un punto
            'filasEncontradas' => $filasEncontradas = array_values(array_unique(array_filter(array_map(
                fn (string $codigo): ?string => $estado['casilleros'][$codigo]['fila'] ?? null,
                $resaltados,
            )))),
            'filaInicial' => $filasEncontradas[0] ?? $delMueble->groupBy('fila')->keys()->sort()->first(),
            'tarifas' => Mueble::tarifasEnPalabras($config['tarifas']),
            'primerOtro' => $casilleros->where('tipo', Casillero::OTRO)->firstWhere('activo', true)['codigo'] ?? null,
        ];
    }

    /**
     * Lo que se busca, entre lo que espera: el número de paquete, el talón (#1024, 1024 o REF-1024), el nombre del
     * destinatario o el casillero. Como mucho 20.
     *
     * "casillero" es el del mueble (o un otro lugar) donde está; si espera con uno escrito a mano que no es del mueble, va
     * vacío y "escrito" dice cuál: tocarlo abriría un casillero que no existe.
     *
     * @return array<int, array{id: int, talon: string, codigo: string, nombre: string, casillero: ?string, escrito: ?string}>
     */
    private function encontrados(array $casilleros): array
    {
        $texto = trim($this->buscar);

        if (mb_strlen($texto) < 2) {
            return [];
        }

        $codigo = Mueble::normalizar($texto);
        $numero = preg_match('/^(?:#|REF-?)?0*(\d{1,7})$/i', $texto, $m) === 1 ? (int) $m[1] : null;

        return Package::query()->deLaOficina()
            ->where('estado', 'pendiente')
            ->where(function ($q) use ($texto, $codigo, $numero, $casilleros): void {
                $q->where('codigo', 'like', '%' . $texto . '%')
                    ->orWhere('destinatario_nombre', 'like', '%' . $texto . '%');

                if ($numero !== null) {
                    $q->orWhere('id', $numero);
                }

                if (isset($casilleros[$codigo])) {
                    $q->orWhere('ubicacion', $codigo);
                }
            })
            ->orderBy('id')
            ->limit(20)
            ->get(['id', 'codigo', 'destinatario_nombre', 'ubicacion'])
            ->map(function (Package $p) use ($casilleros): array {
                $donde = Mueble::normalizar($p->ubicacion);

                return [
                    'id' => (int) $p->id,
                    'talon' => '#' . str_pad((string) $p->id, 4, '0', STR_PAD_LEFT),
                    'codigo' => (string) $p->codigo,
                    'nombre' => self::nombreCorto((string) $p->destinatario_nombre),
                    'casillero' => isset($casilleros[$donde]) ? $donde : null,
                    'escrito' => isset($casilleros[$donde]) ? null : (filled($p->ubicacion) ? (string) $p->ubicacion : null),
                ];
            })
            ->all();
    }

    /** Lo que se muestra al tocar un casillero: cómo está y qué tiene. */
    private function detalle(string $codigo): array
    {
        $codigo = (string) Mueble::normalizar($codigo);
        $config = Mueble::config();
        $estado = Mueble::estado($config)['casilleros'][$codigo] ?? null;

        if ($estado === null) {
            return ['casillero' => null, 'esCasillero' => false, 'palabra' => null, 'marcado' => null, 'paquetes' => [], 'puede' => false];
        }

        $paquetes = Package::query()->deLaOficina()
            ->whereIn('id', $estado['paquetes'])
            ->with('repartidor:id,name')
            ->orderBy('id')
            ->get(['id', 'codigo', 'estado', 'destinatario_nombre', 'costo_almacenaje', 'bultos', 'created_at', 'llego_at', 'almacenaje_desde', 'domicilio', 'domicilio_estado', 'domicilio_repartidor_id', 'domicilio_repartidor']);

        $marcadoAt = $estado['marcado_at'];

        return [
            'casillero' => $estado,
            'esCasillero' => $estado['tipo'] === Casillero::CASILLERO,
            'palabra' => $estado['tipo'] === Casillero::CASILLERO ? self::enPalabras($estado)[1] : null,
            'marcado' => $marcadoAt !== null
                ? 'Lo marcó lleno ' . ($estado['marcado_por'] ?? 'alguien') . ' '
                    . ($marcadoAt->isToday() ? 'hoy' : 'el ' . Domicilio::fechaLegible($marcadoAt)) . ' a las ' . $marcadoAt->format('H:i') . '. '
                    . Mueble::cuandoSeQuita((bool) $estado['marcado_sin_paquetes'])
                : null,
            'puede' => Permisos::puede(Permisos::CASILLEROS),
            'paquetes' => $paquetes->map(function (Package $p) use ($config): array {
                $lugares = Mueble::lugaresDe($p, $config);

                return [
                    'id' => (int) $p->id,
                    'talon' => '#' . str_pad((string) $p->id, 4, '0', STR_PAD_LEFT),
                    'codigo' => (string) $p->codigo,
                    'nombre' => self::nombreCorto((string) $p->destinatario_nombre),
                    'dias' => $p->diasAlmacenaje(),
                    'ocupa' => $lugares === Mueble::TODO ? 'el casillero entero' : Mueble::enLugares($lugares),
                    'tarifa' => CobroDomicilio::bs((float) $p->costo_almacenaje),
                    'porLlegar' => $p->enCamino(),
                    'enRuta' => Mueble::vaEnRuta($p) ? ($p->repartidor?->name ?? $p->domicilio_repartidor ?? 'el repartidor') : null,
                ];
            })->all(),
        ];
    }

    /**
     * El estado de un casillero: su clase (para el color) y su palabra, que va siempre: el color solo no alcanza.
     *
     * @return array{0: string, 1: string}
     */
    public static function enPalabras(array $casillero): array
    {
        $libres = (int) $casillero['capacidad'] - (int) $casillero['usados'];

        return match (true) {
            ! $casillero['activo'] => ['sin-usar', 'sin usar'],
            $casillero['marcado'] => ['a-mano', 'lleno a mano'],
            $libres <= 0 => ['lleno', 'lleno'],
            (int) $casillero['usados'] === 0 => ['vacio', 'vacío'],
            $libres === 1 => ['queda-1', 'queda 1'],
            default => ['con-lugar', 'con lugar'],
        };
    }

    /** "María F.": el nombre y la inicial del apellido, para que entre en el casillero. */
    public static function nombreCorto(string $nombre): string
    {
        $partes = preg_split('/\s+/u', trim($nombre)) ?: [];
        $primero = $partes[0] ?? '';

        return isset($partes[1]) ? $primero . ' ' . mb_strtoupper(mb_substr($partes[1], 0, 1)) . '.' : $primero;
    }

    /** "Lo que va a pasar", en "Armar los casilleros", con lo que hay escrito en el formulario. */
    private function textoVistaPrevia(Get $get): HtmlString
    {
        try {
            $previa = Mueble::vistaPrevia(['filas' => $get('filas'), 'columnas' => $get('columnas'), 'otros' => $get('otros')]);
        } catch (InvalidArgumentException $e) {
            return new HtmlString('<span class="cs-previa-error">' . e($e->getMessage()) . '</span>');
        }

        $casilleros = array_values(array_filter($previa['codigos'], fn (string $c): bool => Mueble::esCodigoDeCasillero($c)));
        $otros = array_values(array_diff($previa['codigos'], $casilleros));

        $lineas = [
            'El mueble queda con ' . self::cuantos(count($casilleros), 'casillero', 'casilleros')
                . ($casilleros !== [] ? ', de ' . $casilleros[0] . ' a ' . end($casilleros) : '')
                . ', más ' . Mueble::enLista($otros) . '.',
            // El primero en uso de los que se escribieron es el que propone el sistema (lo eligió Franz el 19 de noviembre)
            'Lo que no entra en ningún casillero va a ' . $previa['otros_en_uso'][0]
                . (count($previa['otros_en_uso']) > 1
                    ? ', el primero; ' . Mueble::enLista(array_slice($previa['otros_en_uso'], 1)) . (count($previa['otros_en_uso']) > 2 ? ' se eligen' : ' se elige') . ' en la lista al registrar.'
                    : '.'),
        ];

        if ($previa['crear'] !== [] && Mueble::armados()) {
            $lineas[] = 'Se suman: ' . Str::limit(implode(', ', $previa['crear']), 120) . '.';
        }

        if ($previa['quitar'] !== []) {
            $lineas[] = 'Se quitan (están vacíos): ' . Str::limit(implode(', ', $previa['quitar']), 160) . '.';
        }

        if ($previa['ocupados'] !== []) {
            $lineas[] = '<span class="cs-previa-error">' . e(count($previa['ocupados']) === 1
                ? 'No se puede quitar ' . $previa['ocupados'][0] . ' mientras tenga paquetes: primero usa «Cambiar casillero».'
                : 'No se pueden quitar ' . implode(', ', $previa['ocupados']) . ' mientras tengan paquetes: primero usa «Cambiar casillero».') . '</span>';
        }

        if ($previa['reconocidos'] !== []) {
            $ejemplo = $previa['reconocidos'][0];
            $lineas[] = self::cuantos(count($previa['reconocidos']), 'paquete que espera tiene el casillero escrito de otra forma y pasa', 'paquetes que esperan tienen el casillero escrito de otra forma y pasan')
                . " a su forma ({$ejemplo['antes']} → {$ejemplo['despues']}).";
        }

        if ($previa['fuera'] !== []) {
            $lineas[] = self::cuantos(count($previa['fuera']), 'paquete queda', 'paquetes quedan') . ' fuera de los casilleros ('
                . Str::limit(implode(', ', array_unique(array_column($previa['fuera'], 'ubicacion'))), 80)
                . (count($previa['fuera']) === 1 ? '): después cámbialo de casillero.' : '): después cámbialos de casillero.');
        }

        return new HtmlString(collect($lineas)->map(fn (string $l): string => str_starts_with($l, '<span') ? $l : e($l))->implode('<br>'));
    }

    /** "1 casillero", "13 casilleros" */
    private static function cuantos(int $cantidad, string $uno, string $varios): string
    {
        return $cantidad === 1 ? "1 {$uno}" : "{$cantidad} {$varios}";
    }

    /** El casillero de una ventana (por "codigo"). */
    private function casilleroDe(array $datos): ?Casillero
    {
        $codigo = Mueble::normalizar((string) ($datos['codigo'] ?? ''));

        return $codigo !== null ? Casillero::query()->where('codigo', $codigo)->first() : null;
    }

    /** El paquete de "Cambiar casillero" (por "paquete" => id), solo si se le puede cambiar. */
    private function paqueteDe(array $datos): ?Package
    {
        $paquete = Package::query()->deLaOficina()->find((int) ($datos['paquete'] ?? 0));

        return $paquete !== null && CambiarCasillero::puede($paquete) ? $paquete : null;
    }

    private function sinPermiso(): void
    {
        Notification::make()->title('Tu rol no puede hacer eso')->warning()->send();
    }
}
