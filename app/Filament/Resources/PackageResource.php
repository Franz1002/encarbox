<?php

namespace App\Filament\Resources;

use App\Filament\Pages\EntregaPaquete;
use App\Filament\Resources\PackageResource\Pages;
use App\Models\Package;
use App\Models\Movimiento;
use App\Models\SolicitudPaquete;
use App\Models\WhatsappBaja;
use App\Services\CapturaEtiquetas;
use App\Services\Casilleros;
use App\Services\CobroDomicilio;
use App\Services\ComprobanteRemitente;
use App\Services\DevolucionDomicilio;
use App\Services\DevolucionRemitente;
use App\Services\EnvioAOtroLugar;
use App\Services\DevolucionesVendedora;
use App\Services\PagoRemitente;
use App\Services\PaquetesSinRecoger;
use App\Services\Promociones;
use App\Services\Sucursales;
use App\Services\SolicitudesPaquete;
use App\Services\TicketTermico;
use App\Services\Traslados;
use App\Services\WhatsApp\AvisosWhatsapp;
use App\Support\CambiarCasillero;
use App\Support\CasillerosDelRegistro;
use App\Support\Domicilio;
use App\Support\LugarDeEntrega;
use App\Support\Mayusculas;
use App\Support\OpcionesRegistro;
use App\Services\PlazoCustodia;
use App\Support\AccionAvisoPlazo;
use App\Support\Permisos;
use App\Support\Telefono;
use App\Support\VistaPaquetes;
use Filament\Actions\StaticAction;
use Filament\Forms;
use Filament\Forms\Components\Actions\Action as FormAction;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Actions\Action as AccionDelAviso;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\MaxWidth;
use Filament\Tables;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Support\Str;

class PackageResource extends Resource
{
    protected static ?string $model = Package::class;

    // Buscable desde el buscador de arriba (App\Filament\Busqueda\BusquedaGeneral arma los resultados): sin un recurso
    // buscable, Filament no muestra el buscador
    protected static ?string $recordTitleAttribute = 'codigo';
    protected static ?string $modelLabel = 'Paquete';
    protected static ?string $pluralModelLabel = 'Paquetes';
    protected static ?string $navigationLabel = 'Paquetes';
    protected static ?int $navigationSort = 2;
    protected static ?string $navigationIcon = 'heroicon-o-rectangle-stack';

    public const ESTADOS_RECEPCION = [
        'buen_estado' => 'Buen estado',
        'golpeado' => 'Caja golpeada',
        'abierto' => 'Abierto',
        'mojado' => 'Mojado',
    ];

    public const METODOS_PAGO = [
        'efectivo' => 'Efectivo',
        'qr' => 'QR',
    ];

    /**
     * Campos de UN paquete. Se usan en la lista de "crear" ($registro) y en el formulario de "editar".
     *
     * Con el mueble armado y el casillero automático encendido (App\Services\Casilleros), al registrar el casillero va
     * después de la tarifa (lo que ocupa sale de ella y de los bultos) y el celular, los bultos y la tarifa avisan al
     * salir del campo: con eso se vuelve a repartir el recibo.
     */
    protected static function camposPaquete(bool $registro = false, bool $automatico = false): array
    {
        $automatico = $registro && $automatico;
        $casillero = static::campoCasillero($registro, $automatico);

        // Una devolución a la vendedora espera en DEVOLUCIONES, fuera del mueble: no se elige casillero (CreatePackage)
        if ($registro) {
            // Lo que se envía a otro lugar no se guarda aquí (App\Services\EnvioAOtroLugar)
            $casillero->visible(fn (Get $get): bool => ! $get('../../es_devolucion') && ! $get('se_envia'));
        }

        $campos = array_values(array_filter([
            // El pedido que el vendedor anotó en su página, si se trajo de ahí (App\Services\PedidosVendedor): al guardar
            // queda unido a su paquete
            $registro ? Forms\Components\Hidden::make('pedido_id') : null,

            // Si llegó de un celular (App\Services\CapturaEtiquetas): la foto de su etiqueta o que se escribió a mano,
            // quién lo mandó (Registrar entre varios), lo que no se leía bien y, si no se leyó, por qué. Arriba de todo,
            // la foto chiquita para comparar al corregir
            $registro ? Forms\Components\Hidden::make('captura_id') : null,
            $registro ? Forms\Components\Hidden::make('captura_dudas') : null,
            $registro ? Forms\Components\Hidden::make('captura_motivo') : null,
            $registro ? Forms\Components\Hidden::make('captura_de') : null,
            $registro ? Forms\Components\Hidden::make('captura_mano') : null,
            $registro ? Forms\Components\Placeholder::make('captura_foto')
                ->hiddenLabel()
                ->visible(fn (Get $get): bool => (int) $get('captura_id') > 0)
                ->content(fn (Get $get): HtmlString => CapturaEtiquetas::enLaLista(
                    (int) $get('captura_id'),
                    $get('captura_dudas'),
                    $get('captura_motivo'),
                    $get('captura_de'),
                    filled($get('captura_mano')),
                ))
                ->columnSpanFull() : null,

            // Con mayúscula al empezar cada nombre (App\Support\Mayusculas): se corrige al salir del campo y, al
            // registrar, también al guardar. En Editar solo si se toca el campo: guardar otro dato no cambia el nombre
            // de antes (la bitácora lo anotaría como si la persona lo hubiera cambiado)
            // Al registrar no va al servidor al salir del campo (28 de noviembre): con 45 paquetes, cada ida y vuelta
            // redibujaba todo el formulario y tardaba segundos. La mayúscula la pone la página (public/js/registro.js,
            // la misma regla) y el servidor la vuelve a poner al guardar
            Forms\Components\TextInput::make('destinatario_nombre')
                ->label(fn (Get $get): string => $registro && $get('../../es_devolucion') ? 'Vendedora (a quien se le devuelve)' : 'Destinatario')
                // En una devolución, la destinataria es la vendedora: al escribir, las sugerencias de vendedores, como en
                // el remitente (public/js/registro.js), que llenan también su celular
                ->extraInputAttributes(fn (Get $get): array => $registro && $get('../../es_devolucion')
                    ? ['data-eb-remitente' => route('filament.admin.registro.remitentes'), 'data-eb-celular' => 'destinatario_telefono', 'autocomplete' => 'off']
                    // Al registrar, los clientes de ese remitente y los demás (DestinatariosController, 22 de diciembre)
                    : ($registro ? [
                        'data-eb-remitente' => route('filament.admin.registro.destinatarios'),
                        'data-eb-celular' => 'destinatario_telefono',
                        'data-eb-de' => 'remitente_telefono',
                        'data-eb-sigue' => 'descripcion',
                        'autocomplete' => 'off',
                    ] : []), merge: true)
                ->required()
                ->live(onBlur: true, condition: ! $registro)
                ->afterStateUpdated(fn (?string $state, Forms\Set $set) => $set('destinatario_nombre', Mayusculas::nombre($state)))
                ->dehydrateStateUsing(fn (?string $state): ?string => $registro ? Mayusculas::nombre($state) : $state),

            // Con el país a la izquierda (Telefono::conPais): Bolivia si va sin código. En Editar se ve como lo dice el
            // personal (los 8 dígitos, o «+54 9 11…»); se guarda igual (+591…), así guardar sin tocarlo no cambia nada
            Telefono::conPais(Forms\Components\TextInput::make('destinatario_telefono'))
                ->label('Celular del destinatario')
                ->required()
                ->rule(Telefono::regla())
                ->live(onBlur: true, condition: $automatico)
                ->formatStateUsing(fn (?string $state): ?string => filled($state) ? Telefono::corto($state) : $state)
                ->extraFieldWrapperAttributes($registro ? ['class' => 'eb-r-sin-ayuda'] : [])
                ->helperText(Telefono::AYUDA),

            // Con mayúscula al empezar y al empezar cada parte después de «;», que es el talón de un bulto (igual que el
            // nombre: en Editar, solo si se toca)
            Forms\Components\TextInput::make('descripcion')
                ->label('Descripción')
                ->required()
                ->maxLength(120)
                ->live(onBlur: true, condition: ! $registro)
                ->afterStateUpdated(fn (?string $state, Forms\Set $set) => $set('descripcion', Mayusculas::descripcion($state)))
                ->dehydrateStateUsing(fn (?string $state): ?string => $registro ? Mayusculas::descripcion($state) : $state)
                ->helperText(self::descripcionesRapidas($registro))
                // En el celular, de un toque y con «Varios» ya puesto (23 de diciembre, 1A)
                ->extraFieldWrapperAttributes(fn (Forms\Components\TextInput $component): array => $registro
                    ? self::deUnToque($component->getStatePath(), (array) config('encarbox.descripciones_rapidas', []), CapturaEtiquetas::DESCRIPCION)
                    : [])
                ->columnSpanFull(),

            Forms\Components\TextInput::make('bultos')
                ->label('Bultos')
                ->numeric()
                ->minValue(1)
                ->default(1)
                // Al registrar, también para el título del paquete ("2 bultos"), que se ve aunque "Más datos" esté cerrado
                ->live(onBlur: true, condition: $automatico || $registro)
                ->required(),

            // Dónde lo recoge el destinatario (App\Services\Traslados; V4, paso 6, Franz eligió 1A): solo con más de una
            // sucursal atendiendo. Vacío: aquí, como siempre
            $registro ? Forms\Components\Select::make('destino_id')
                ->label('¿Dónde lo recoge?')
                ->options(fn ($livewire): array => Traslados::destinos(CasillerosDelRegistro::origen($livewire)))
                ->placeholder(fn ($livewire): string => 'Aquí, en ' . Sucursales::nombreDe(CasillerosDelRegistro::origen($livewire)))
                ->native(true)
                ->in(fn ($livewire): array => array_keys(Traslados::destinos(CasillerosDelRegistro::origen($livewire))))
                ->validationMessages(['in' => 'Elige una sucursal de la lista.'])
                ->visible(fn (Get $get): bool => Sucursales::hayVarias() && ! $get('../../es_devolucion') && ! $get('se_envia'))
                ->live()
                // El casillero que se había elegido a mano es del otro mueble: vuelve a automático
                ->afterStateUpdated(function (Forms\Set $set) use ($automatico): void {
                    if ($automatico) {
                        $set('ubicacion', Casilleros::AUTOMATICO);
                    }
                })
                ->helperText(fn (?string $state): ?string => filled($state)
                    ? 'Viaja a ' . Sucursales::nombreDe((int) $state) . ': el casillero es de allá, y al destinatario se le avisa cuando lo reciban.'
                    : null)
                ->columnSpanFull() : null,

            ...($registro ? self::camposEnvioAlRegistrar() : []),

            $automatico ? null : $casillero,

            Forms\Components\TextInput::make('costo_almacenaje')
                ->label('Tarifa de almacenaje')
                // Una devolución a la vendedora no cuesta nada: se guarda en Bs 0 (CreatePackage)
                ->visible(fn (Get $get): bool => ! ($registro && ($get('../../es_devolucion') || $get('se_envia'))))
                ->numeric()
                ->minValue(0)
                ->prefix('Bs.')
                ->default(fn() => config('encarbox.costo_por_defecto'))
                ->disabled(fn(string $operation, ?\Illuminate\Database\Eloquent\Model $record) => $operation === 'edit' && $record?->estado === 'entregado')
                // Avisa al salir del campo: con ella se reparten los casilleros y se suma lo que paga el remitente
                ->live(onBlur: true, condition: $automatico || $registro)
                ->helperText(fn (string $operation, ?\Illuminate\Database\Eloquent\Model $record) => $operation === 'edit' && $record?->estado === 'entregado'
                    ? 'Por cada ' . config('encarbox.periodo_dias') . ' días.'
                    : self::tarifasRapidas($registro))
                ->extraFieldWrapperAttributes(fn (Forms\Components\TextInput $component): array => $registro
                    ? self::deUnToque($component->getStatePath(), array_map(floatval(...), (array) config('encarbox.tarifas_rapidas', [])))
                    : [])
                ->required(),

            $automatico ? $casillero : null,

            // El remitente paga el almacenaje ahora (App\Services\PagoRemitente), paquete por paquete: solo al registrar.
            // Cómo pagó se elige una vez, abajo, en "Pago del remitente"
            $registro ? Forms\Components\Checkbox::make('pago_remitente')
                ->label('El remitente paga el almacenaje ahora')
                ->extraFieldWrapperAttributes(['class' => 'eb-r-opcion'])
                ->visible(fn (Get $get): bool => ! $get('../../es_devolucion') && ! $get('se_envia'))
                ->helperText('Paga la tarifa: los primeros ' . config('encarbox.periodo_dias') . ' días. Si el destinatario lo retira después, paga solo lo que siga.')
                ->live() : null,

            Forms\Components\ToggleButtons::make('estado_recepcion')
                ->label('Estado al recibir')
                ->options(self::ESTADOS_RECEPCION)
                ->colors([
                    'buen_estado' => 'success',
                    'golpeado' => 'warning',
                    'abierto' => 'danger',
                    'mojado' => 'danger',
                ])
                ->default('buen_estado')
                ->inline()
                ->live(condition: $registro)
                ->required(),

            Forms\Components\Toggle::make('fragil')
                ->label('Frágil')
                ->live(condition: $registro),

            Forms\Components\Toggle::make('contiene_valores')
                ->label('Contiene valores (dinero, joyas, documentos)')
                ->helperText('Solo en sobre o caja cerrada. El valor declarado es la responsabilidad máxima.')
                ->live(),

            Forms\Components\TextInput::make('valor_declarado')
                ->label('Valor declarado')
                ->numeric()
                ->prefix('Bs.')
                ->required(fn(Get $get) => (bool) $get('contiene_valores'))
                ->minValue(fn(Get $get) => $get('contiene_valores') ? 1 : 0)
                ->helperText(fn(Get $get) => $get('contiene_valores')
                    ? 'Obligatorio cuando el paquete contiene valores.'
                    : 'Opcional. Sin valor declarado, la responsabilidad máxima es Bs 100.'),

            // Sin interruptor de domicilio, ni al registrar ni en Editar (20 de noviembre, a pedido de Franz: estaba en
            // vano): el domicilio lo pide el destinatario por WhatsApp ("Quiero domicilio") y el sistema lo arma solo,
            // con su ubicación y su cobro; se atiende desde el Mapa de domicilios. Editar no lo toca

            Forms\Components\Section::make('Más datos (opcional)')
                ->collapsed()
                ->schema([
                    Forms\Components\TextInput::make('destinatario_ci')
                        ->label('Carnet del destinatario'),
                    Forms\Components\Textarea::make('observaciones')
                        ->label('Observaciones')
                        ->rows(2)
                        ->columnSpanFull(),
                ])
                ->columns(2)
                ->columnSpanFull(),
        ]));

        if (! $registro) {
            return $campos;
        }

        // Al registrar (25 de noviembre, a pedido de Franz: con 35 paquetes el formulario era largo), a la vista solo lo
        // de todos los paquetes: el destinatario, su celular, qué es, la tarifa con su casillero y si paga el remitente.
        // Lo que casi nunca cambia va en "Más datos", cerrado y con sus valores de siempre; lo que se cambia ahí se ve
        // igual en el título del paquete ("2 bultos · Frágil"). Si algo de adentro tiene un error, Filament lo abre solo
        $aparte = ['bultos', 'estado_recepcion', 'fragil', 'contiene_valores', 'valor_declarado'];
        $esencial = [];
        $mas = [];

        foreach ($campos as $campo) {
            if ($campo instanceof Forms\Components\Section) {
                // El carnet y las observaciones, que ya iban en su sección cerrada
                $mas = [...$mas, ...$campo->getChildComponents()];
            } elseif (method_exists($campo, 'getName') && in_array($campo->getName(), $aparte, true)) {
                $mas[] = $campo;
            } else {
                $esencial[] = $campo;
            }
        }

        // Se dibujan recién al abrir «Más datos» (28 de noviembre: con 45 paquetes, cerrados pesaban casi la mitad de cada
        // vuelta al servidor). Escondidos se guardan igual, con sus valores de siempre, y no se revisan; con algo que no es
        // lo de siempre (un error que mostrar, un frágil) se ven aunque el interruptor esté apagado
        return [
            ...$esencial,
            Forms\Components\Toggle::make('mas_datos')
                // En el celular es «Más opciones», y abre además «Se envía a otro lugar» y el pago del remitente
                // (public/css/registro.css)
                ->label(new HtmlString('<span class="eb-r-pc">Más datos: bultos, cómo llegó, frágil, valores, carnet y observaciones</span><span class="eb-r-cel">Más opciones</span>'))
                ->extraFieldWrapperAttributes(['class' => 'eb-r-mas'])
                ->default(false)
                ->dehydrated(false)
                ->live()
                ->columnSpanFull(),
            Forms\Components\Group::make($mas)
                ->visible(fn (Get $get): bool => (bool) $get('mas_datos') || self::masDatosCambiados($get))
                ->dehydratedWhenHidden()
                ->columns(2)
                ->columnSpanFull(),
        ];
    }

    /**
     * «Se envía a otro lugar», en cada paquete del registro (App\Services\EnvioAOtroLugar, 22 de diciembre, 2A). Ninguno es una
     * columna: los guarda ese servicio. Los datos aparecen al marcar la casilla.
     *
     * @return array<int, Forms\Components\Component>
     */
    private static function camposEnvioAlRegistrar(): array
    {
        $seEnvia = fn (Get $get): bool => (bool) $get('se_envia') && ! $get('../../es_devolucion');

        return [
            Forms\Components\Checkbox::make('se_envia')
                ->label('Se envía a otro lugar (por flota o encomienda)')
                ->extraFieldWrapperAttributes(['class' => 'eb-r-opcion'])
                ->visible(fn (Get $get): bool => ! $get('../../es_devolucion'))
                ->live()
                ->columnSpanFull(),
            Forms\Components\Grid::make(['default' => 1, 'sm' => 2])
                ->visible($seEnvia)
                ->schema(self::camposEnvio('enviado_'))
                ->extraAttributes(['class' => 'eb-r-envio'])
                ->columnSpanFull(),
        ];
    }

    /** A dónde, con quién, la guía y qué día salió: al registrar y en «Enviar a otro lugar». */
    private static function camposEnvio(string $prefijo = ''): array
    {
        return [
            Forms\Components\TextInput::make($prefijo . 'a')
                ->label('¿A dónde se envía?')
                ->placeholder('Quillacollo, Oruro, Santa Cruz…')
                ->datalist(fn (): array => EnvioAOtroLugar::lugares())
                ->autocomplete(false)
                ->required()
                ->maxLength(EnvioAOtroLugar::MAX_LUGAR)
                ->validationMessages(['required' => 'Escribe a dónde se envía.']),
            Forms\Components\TextInput::make($prefijo . 'con')
                ->label('Con qué flota o encomienda (opcional)')
                ->datalist(fn (): array => EnvioAOtroLugar::transportes())
                ->autocomplete(false)
                ->maxLength(EnvioAOtroLugar::MAX_LUGAR),
            Forms\Components\TextInput::make($prefijo . 'guia')
                ->label('Número de guía (opcional)')
                ->autocomplete(false)
                ->maxLength(EnvioAOtroLugar::MAX_GUIA),
            Forms\Components\DatePicker::make($prefijo . 'el')
                ->label('¿Qué día salió?')
                ->default(fn (): string => now()->toDateString())
                ->maxDate(fn () => now()->endOfDay())
                ->required()
                ->validationMessages(['required' => 'Elige qué día salió.', 'before_or_equal' => 'No puede ser después de hoy.'])
                ->helperText($prefijo !== '' ? 'Al destinatario no se le avisa nada, y no lleva costo ni casillero.' : null),
        ];
    }

    /**
     * «Enviar a otro lugar» (App\Services\EnvioAOtroLugar, 1A): uno que ya esperaba aquí. Viene con el almacenaje que debe, si
     * no llegó hoy, y se puede dejar sin cobro. Revisa el permiso otra vez al guardar.
     */
    public static function accionEnviar(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('enviar_otro_lugar')
            ->label('Enviar a otro lugar')
            ->icon('heroicon-o-paper-airplane')
            ->color('gray')
            ->visible(fn (Package $record): bool => EnvioAOtroLugar::puede($record))
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            ->modalIcon('heroicon-o-paper-airplane')
            ->modalHeading(fn (Package $record): string => 'Enviar ' . $record->codigo . ' a otro lugar')
            ->modalDescription(fn (Package $record): string => 'Para ' . trim((string) $record->destinatario_nombre) . ', de ' . trim((string) $record->remitente_nombre)
                . '. ' . (($dias = $record->diasEnOficina()) === 0 ? 'Llegó hoy.' : 'Lleva ' . ($dias === 1 ? '1 día' : "{$dias} días") . ' en la oficina.')
                . ' Deja de esperar y libera su casillero. Al destinatario no se le avisa.')
            ->modalSubmitActionLabel('Enviar')
            ->modalWidth(MaxWidth::Large)
            ->form(fn (Package $record): array => [
                ...self::camposEnvio(),
                Forms\Components\Toggle::make('sin_cobro')
                    ->label('Sin cobro')
                    ->helperText(($falta = EnvioAOtroLugar::porCobrar($record)) > 0
                        ? 'Debe ' . CobroDomicilio::bs($falta) . ' de almacenaje. Enciéndelo si no se lo vas a cobrar.'
                        : 'No debe almacenaje. Apágalo si igual le cobras algo.')
                    ->default($falta <= 0)
                    ->live(),
                Forms\Components\TextInput::make('cobro')
                    ->label('Cobrado por el almacenaje')
                    ->numeric()
                    ->prefix('Bs')
                    ->minValue(0.01)
                    ->default($falta ?: null)
                    ->required(fn (Get $get): bool => ! $get('sin_cobro'))
                    ->visible(fn (Get $get): bool => ! $get('sin_cobro')),
                Forms\Components\ToggleButtons::make('metodo')
                    ->label('Cómo pagó')
                    ->options(self::METODOS_PAGO)
                    ->default('efectivo')
                    ->inline()
                    ->in(array_keys(self::METODOS_PAGO))
                    ->required(fn (Get $get): bool => ! $get('sin_cobro'))
                    ->visible(fn (Get $get): bool => ! $get('sin_cobro')),
            ])
            ->action(function (Package $record, array $data, Tables\Actions\Action $action): void {
                abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);
                $cobro = ($data['sin_cobro'] ?? true) ? 0.0 : (float) ($data['cobro'] ?? 0);

                try {
                    $hecho = EnvioAOtroLugar::enviar($record, auth()->user(), $data, $cobro, $data['metodo'] ?? null);
                } catch (\InvalidArgumentException $e) {
                    Notification::make()->title('No se pudo enviar')->body($e->getMessage())->warning()->send();
                    $action->halt();

                    return;
                }

                if (! $hecho) {
                    Notification::make()
                        ->title('Ya no se puede enviar')
                        ->body('Ya no espera en la oficina: se entregó, pasó a domicilio o alguien ya lo cambió.')
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title($record->codigo . ': ' . EnvioAOtroLugar::etiqueta($record->fresh()))
                    ->body(DevolucionRemitente::textoCobro($cobro, $data['metodo'] ?? null) . '. Está en Paquetes → Entregados.')
                    ->success()
                    ->send();
            });
    }

    /**
     * Lo que más se escribe en la descripción, de un toque (22 de diciembre, a pedido de Franz: «Varios» sin escribirlo). Las
     * de config/encarbox.php (descripciones_rapidas); el botón lo escribe public/js/registro.js. En Registrar, el elegido
     * queda marcado y, en el celular, «Otro…» muestra el campo (deUnToque).
     */
    public static function descripcionesRapidas(bool $registro = false): HtmlString
    {
        $botones = collect(config('encarbox.descripciones_rapidas', []))
            ->map(fn (string $texto): string => '<button type="button" class="eb-tarifa-rapida" data-descripcion="' . e($texto) . '"'
                // Sin mousedown.prevent, tocarlo saca el foco del campo, que se corrige solo y pierde el «;» de «camisa;»
                . ' x-on:mousedown.prevent x-on:click="window.EncarboxDescripcionRapida && window.EncarboxDescripcionRapida($el)' . ($registro ? '; otra = false" x-bind:aria-pressed="String(puesta === $el.dataset.descripcion)' : '') . '">' . e($texto) . '</button>')
            ->implode('') . ($registro ? self::botonOtra('Otro…') : '');

        return new HtmlString(
            ($botones !== '' ? '<span class="eb-tarifas-rapidas" role="group" aria-label="Descripción de un toque">' . $botones . '</span>' : '')
            . '<span class="eb-tarifas-nota">Varios bultos: sepáralos con ; (ej.: camisa; libro) y cada talón mostrará el suyo</span>'
        );
    }

    /**
     * Debajo de la tarifa: los precios de un toque (encarbox.tarifas_rapidas: Bs 2, 3, 5 y 7) y para qué es. El botón
     * escribe el precio en el campo y sale de él, como si lo hubieran tecleado: así se reparten los casilleros y se suma
     * lo que paga el remitente igual que siempre (public/js/registro.js, EncarboxTarifaRapida). En Registrar, como las
     * descripciones: la elegida queda marcada y, en el celular, «Otra» muestra el campo.
     */
    public static function tarifasRapidas(bool $registro = false): HtmlString
    {
        $botones = collect(config('encarbox.tarifas_rapidas', []))
            ->map(fn ($monto) => (float) $monto)
            ->filter(fn (float $monto) => $monto >= 0)
            ->map(fn (float $monto) => '<button type="button" class="eb-tarifa-rapida" data-tarifa="' . e((string) $monto) . '"'
                . ' x-on:click="window.EncarboxTarifaRapida && window.EncarboxTarifaRapida($el)' . ($registro ? '; otra = false" x-bind:aria-pressed="String(puesta === Number($el.dataset.tarifa))' : '') . '">'
                . e(CobroDomicilio::bs($monto)) . '</button>')
            ->implode('') . ($registro ? self::botonOtra('Otra') : '');

        return new HtmlString(
            ($botones !== '' ? '<span class="eb-tarifas-rapidas" role="group" aria-label="Tarifa de un toque">' . $botones . '</span>' : '')
            . '<span class="eb-tarifas-nota">Por cada ' . e((string) config('encarbox.periodo_dias')) . ' días, según el tamaño. La paga el destinatario al retirar, o el remitente al dejarlo.</span>'
        );
    }

    /** «Otro…», al lado de los de un toque: en el celular muestra el campo para escribirlo. */
    private static function botonOtra(string $texto): string
    {
        return '<button type="button" class="eb-tarifa-rapida eb-r-cel" x-on:mousedown.prevent'
            . ' x-on:click="otra = true; $nextTick(() => { const campo = $root.querySelector(\'input\'); campo.focus(); campo.select() })"'
            . ' x-bind:aria-pressed="String(otra || puesta === undefined)">' . e($texto) . '</button>';
    }

    /**
     * Un campo que en el celular se elige de un toque (23 de diciembre, a pedido de Franz, 1A): mientras lo puesto es una
     * de las opciones, se ven solo los botones; con otra cosa, o con «Otro…», el campo de siempre. Lo muestra o lo esconde
     * public/css/registro.css, solo en pantallas angostas: en la computadora no cambia. $deEntrada: lo que se pone solo, en
     * el celular, en un paquete nuevo que no lo tiene.
     *
     * @param  array<int, string|float>  $opciones
     * @return array<string, string|HtmlString>
     */
    private static function deUnToque(string $ruta, array $opciones, ?string $deEntrada = null): array
    {
        $ruta = Js::from($ruta);

        // En HtmlString: el campo de Filament pasa sus atributos por dos componentes, y cada uno escapaba las comillas otra vez.
        // Adentro no hay comillas dobles: Js::from las escribe como \u0022
        return ['class' => 'eb-toque', ...array_map(fn (string $js): HtmlString => new HtmlString($js), array_filter([
            // Un número se compara como número: «3», «3.0» y 3 son la misma tarifa
            'x-data' => '{ otra: false, opciones: ' . Js::from(array_values($opciones)) . ', get puesta() {'
                . " const valor = String(this.\$wire.\$get({$ruta}) ?? '').trim();"
                . " return this.opciones.find(o => typeof o === 'number' ? valor !== '' && Number(valor) === o : valor === o); } }",
            'x-bind:data-corto' => "! otra && puesta !== undefined ? 'si' : 'no'",
            'x-init' => $deEntrada === null ? null
                : "if (window.matchMedia('(max-width: 767px)').matches && String(\$wire.\$get({$ruta}) ?? '').trim() === '') \$wire.\$set({$ruta}, " . Js::from($deEntrada) . ', false)',
        ]))];
    }

    /** ¿Algo de «Más datos» no es lo de siempre? Entonces se ve, aunque el interruptor esté apagado. */
    public static function masDatosCambiados(Get $get): bool
    {
        return (int) ($get('bultos') ?: 1) !== 1
            || ! in_array($get('estado_recepcion'), [null, '', 'buen_estado'], true)
            || (bool) $get('fragil')
            || (bool) $get('contiene_valores')
            || filled($get('valor_declarado'))
            || filled($get('destinatario_ci'))
            || filled($get('observaciones'));
    }

    /**
     * «Devolver al remitente» (App\Services\DevolucionRemitente): por qué (viene escrito lo de siempre) y el almacenaje,
     * sin cobro de entrada; si se cobra, cuánto (lo que falta pagar) y cómo. Revisa el permiso otra vez al guardar.
     */
    public static function accionDevolver(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('devolver_remitente')
            ->label('Devolver al remitente')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->visible(fn (Package $record): bool => DevolucionRemitente::puede($record))
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            ->modalIcon('heroicon-o-arrow-uturn-left')
            ->modalHeading(fn (Package $record): string => 'Devolver ' . $record->codigo . ' al remitente')
            ->modalDescription(fn (Package $record): string => 'Para ' . trim((string) $record->destinatario_nombre)
                . ', de ' . trim((string) $record->remitente_nombre) . '. Lleva ' . $record->diasAlmacenaje() . ' días en la oficina. '
                . 'Deja de esperar, libera su casillero y no cuenta como entregado al cliente. Queda en la bitácora.')
            ->modalSubmitActionLabel('Devolver')
            ->modalWidth(\Filament\Support\Enums\MaxWidth::Large)
            ->form(fn (Package $record): array => [
                Forms\Components\TextInput::make('motivo')
                    ->label('Por qué se devuelve')
                    ->default(DevolucionRemitente::MOTIVO_SUGERIDO)
                    ->required()
                    ->maxLength(DevolucionRemitente::MAX_MOTIVO)
                    ->validationMessages(['required' => 'Escribe por qué se devuelve.']),
                Forms\Components\Toggle::make('sin_cobro')
                    ->label('Sin cobro')
                    ->helperText(($falta = DevolucionRemitente::porCobrar($record)) > 0
                        ? 'El almacenaje que falta pagar es ' . CobroDomicilio::bs($falta) . '. Apágalo para cobrárselo al remitente.'
                        : 'No falta pagar almacenaje.')
                    ->default(true)
                    ->live(),
                Forms\Components\TextInput::make('cobro')
                    ->label('Cobrado al remitente')
                    ->numeric()
                    ->prefix('Bs')
                    ->minValue(0.01)
                    ->default(DevolucionRemitente::porCobrar($record) ?: null)
                    ->required(fn (Get $get): bool => ! $get('sin_cobro'))
                    ->visible(fn (Get $get): bool => ! $get('sin_cobro')),
                Forms\Components\ToggleButtons::make('metodo')
                    ->label('Cómo pagó')
                    ->options(self::METODOS_PAGO)
                    ->default('efectivo')
                    ->inline()
                    ->in(array_keys(self::METODOS_PAGO))
                    ->required(fn (Get $get): bool => ! $get('sin_cobro'))
                    ->visible(fn (Get $get): bool => ! $get('sin_cobro')),
            ])
            ->action(function (Package $record, array $data, Tables\Actions\Action $action): void {
                abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);
                $cobro = ($data['sin_cobro'] ?? true) ? 0.0 : (float) ($data['cobro'] ?? 0);

                try {
                    $hecho = DevolucionRemitente::devolver($record, auth()->user(), (string) ($data['motivo'] ?? ''), $cobro, $data['metodo'] ?? null);
                } catch (\InvalidArgumentException $e) {
                    Notification::make()->title('No se pudo devolver')->body($e->getMessage())->warning()->send();
                    $action->halt();

                    return;
                }

                if (! $hecho) {
                    Notification::make()
                        ->title('Ya no se puede devolver')
                        ->body('Ya no espera en la oficina: se entregó, pasó a domicilio o alguien ya lo cambió.')
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title($record->codigo . ' se devolvió al remitente')
                    ->body(DevolucionRemitente::textoCobro($cobro, $data['metodo'] ?? null) . '. Está en Paquetes → Entregados.')
                    ->success()
                    ->send();
            });
    }

    /**
     * «Mandar a otra sucursal» (22 de diciembre, a pedido de Franz): el cliente prefiere recogerlo en otra y ya esperaba
     * aquí (App\Services\Traslados::mandar). Revisa el permiso y el paquete otra vez al guardar.
     */
    public static function accionMandar(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('mandar_sucursal')
            ->label('Mandar a otra sucursal')
            ->icon('heroicon-o-arrows-right-left')
            ->color('gray')
            ->visible(fn (Package $record): bool => Traslados::puedeMandar($record))
            ->authorize(fn (Package $record): bool => Traslados::puedeMandar($record))
            ->modalIcon('heroicon-o-arrows-right-left')
            ->modalHeading(fn (Package $record): string => 'Mandar ' . $record->codigo . ' a otra sucursal')
            ->modalDescription(fn (Package $record): string => 'Para ' . trim((string) $record->destinatario_nombre) . '. '
                . (($debe = max(0.0, round($record->almacenajeTotal() - (float) $record->almacenaje_pagado, 2))) > 0
                    ? 'Hoy debe ' . CobroDomicilio::bs($debe) . ' de almacenaje: sigue contando y lo cobra la otra sucursal al entregarlo. '
                    : '')
                . 'Queda en camino, y al cliente se le avisa con la dirección de allá cuando lo reciban.')
            ->modalWidth(MaxWidth::Medium)
            ->modalSubmitActionLabel('Mandar')
            ->form(fn (Package $record): array => [
                Forms\Components\Select::make('destino')
                    ->label('¿Dónde lo va a recoger?')
                    ->options($destinos = Traslados::destinos((int) $record->sucursal_id))
                    ->default(count($destinos) === 1 ? array_key_first($destinos) : null)
                    ->in(array_keys($destinos))
                    ->native(true)
                    ->required()
                    ->validationMessages(['required' => 'Elige la sucursal.', 'in' => 'Elige una sucursal de la lista.']),
            ])
            ->action(function (Package $record, array $data): void {
                try {
                    $casillero = Traslados::mandar($record, (int) $data['destino'], auth()->user());
                } catch (\InvalidArgumentException $e) {
                    Notification::make()->title('No se pudo mandar')->body($e->getMessage())->warning()->send();

                    return;
                }

                Notification::make()
                    ->title($record->codigo . ' va a ' . Sucursales::nombreDe((int) $data['destino']))
                    ->body('Sácalo de su casillero y ponlo con lo que viaja' . ($casillero !== null ? ": allá va en {$casillero}. " : '. ')
                        . \App\Filament\Pages\Traslados::imprimirTalon($record))
                    ->success()
                    ->duration(15000)
                    ->send();
            });
    }

    /**
     * Responderle a la vendedora lo que pidió sobre este paquete desde su página (App\Services\SolicitudesPaquete, 22 de
     * diciembre): corregir el celular o devolvérselo. Solo está mientras espera una respuesta.
     */
    public static function accionSolicitud(string $tipo): Tables\Actions\Action
    {
        $celular = $tipo === SolicitudPaquete::CELULAR;

        return Tables\Actions\Action::make('solicitud_' . $tipo)
            ->label($celular ? 'Celular mal' : 'Pide devolución')
            ->icon($celular ? 'heroicon-m-device-phone-mobile' : 'heroicon-m-arrow-uturn-left')
            ->color('warning')
            ->visible(fn (Package $record): bool => SolicitudesPaquete::puedeAtender() && SolicitudesPaquete::abierta($record, $tipo) !== null)
            ->authorize(fn (): bool => SolicitudesPaquete::puedeAtender())
            ->modalHeading($celular ? 'La vendedora dice que el celular está mal' : 'La vendedora pide que se lo devuelvan')
            ->modalDescription(function (Package $record) use ($tipo, $celular): string {
                $pide = SolicitudesPaquete::abierta($record, $tipo);
                $quien = trim((string) $record->remitente_nombre) . ', sobre el de ' . trim((string) $record->destinatario_nombre) . ' (' . $record->codigo . '). ';

                return $quien . ($celular
                    ? 'Tenemos el ' . Telefono::corto($record->destinatario_telefono) . ' y dice que es el ' . Telefono::corto($pide?->celular)
                        . '. Con ese celular se entrega el paquete: si tienes duda, llámala antes al ' . Telefono::corto($record->remitente_telefono) . '.'
                    : ($pide?->nota !== null ? '«' . $pide->nota . '». ' : '') . 'Si le dices que sí, le avisamos que puede pasar. Cuando venga, usa «Devolver al remitente».');
            })
            ->modalWidth('lg')
            ->modalSubmitActionLabel('Responder')
            ->form([
                Forms\Components\ToggleButtons::make('decision')
                    ->label('¿Qué le respondes?')
                    ->options($celular ? ['si' => 'Corregirlo', 'no' => 'No cambiarlo'] : ['si' => 'Sí, puede pasar', 'no' => 'No se puede'])
                    ->default('si')
                    ->inline()
                    ->required()
                    ->in(['si', 'no'])
                    ->live(),
                Forms\Components\Toggle::make('avisar')
                    ->label('Enviarle a su cliente el aviso, al número nuevo')
                    ->helperText('Cada aviso tiene costo.')
                    ->default(true)
                    ->visible(fn (Get $get, Package $record): bool => $celular && $get('decision') === 'si' && static::puedeAvisarOtraVez($record)),
                Forms\Components\TextInput::make('respuesta')
                    ->label(fn (Get $get): string => $get('decision') === 'no' ? '¿Por qué no? Lo lee la vendedora' : 'Un mensaje para ella (opcional)')
                    ->maxLength(SolicitudesPaquete::LARGO)
                    ->required(fn (Get $get): bool => $get('decision') === 'no'),
            ])
            ->action(function (Package $record, array $data, Tables\Actions\Action $action) use ($tipo, $celular): void {
                $pide = SolicitudesPaquete::abierta($record, $tipo);
                $si = $data['decision'] === 'si';

                try {
                    $hecho = $pide !== null && SolicitudesPaquete::responder($pide, auth()->user(), $si, $data['respuesta'] ?? null);
                } catch (\InvalidArgumentException $e) {
                    Notification::make()->title($e->getMessage())->warning()->send();
                    $action->halt();

                    return;
                }

                if (! $hecho) {
                    Notification::make()->title('Ya no hace falta')->body('Otra persona le respondió, ella lo canceló o el paquete ya no espera.')->warning()->send();

                    return;
                }

                Notification::make()
                    ->title(match (true) { ! $si => 'Le respondiste a la vendedora', $celular => 'Celular corregido', default => 'Le avisamos que puede pasar' })
                    ->success()
                    ->send();

                if ($si && $celular && ($data['avisar'] ?? false)) {
                    static::enviarAvisoOtraVez($record->refresh());
                }
            });
    }

    /**
     * «Enviar el aviso otra vez» (25 de noviembre, a pedido de Franz): el aviso de WhatsApp al destinatario, con sus
     * botones («Retiro en oficina», «Quiero domicilio»), de nuevo. Sobre todo después de corregir su celular en
     * Editar, que también lo ofrece al guardar (EditPackage). Con la confirmación antes, porque cada aviso tiene costo.
     * Solo con la API de WhatsApp encendida y con el paquete en la oficina.
     */
    public static function accionAvisoOtraVez(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('aviso_otra_vez')
            ->label('Enviar el aviso otra vez')
            ->icon('heroicon-o-chat-bubble-left-ellipsis')
            ->color('gray')
            ->visible(fn (Package $record): bool => static::puedeAvisarOtraVez($record))
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-chat-bubble-left-ellipsis')
            ->modalHeading('Enviar el aviso otra vez')
            ->modalDescription(fn (Package $record): string => 'Le llega a ' . $record->destinatario_nombre . ', al '
                . Telefono::corto($record->destinatario_telefono) . ', el aviso de su paquete ' . $record->codigo
                . ' con sus botones para elegir cómo recibirlo. Revisa que el celular esté bien: cada aviso tiene costo.')
            ->modalSubmitActionLabel('Enviar por WhatsApp')
            ->action(fn (Package $record) => static::enviarAvisoOtraVez($record));
    }

    /** ¿Se le puede volver a enviar el aviso? El paquete en la oficina, con celular, y quien lo pide registra paquetes. */
    public static function puedeAvisarOtraVez(Package $paquete): bool
    {
        return (bool) config('encarbox.whatsapp_api_enabled')
            && $paquete->estado === 'pendiente'
            && filled($paquete->destinatario_telefono)
            && Permisos::puede(Permisos::REGISTRAR);
    }

    /** Envía el aviso y dice cómo le fue (si no salió, por qué y qué hacer). */
    public static function enviarAvisoOtraVez(Package $paquete): void
    {
        // Lo mismo que esconde el botón, por si el pedido llega igual
        abort_unless(static::puedeAvisarOtraVez($paquete), 403);

        $envio = app(AvisosWhatsapp::class)->enviarAviso($paquete);

        if ($envio['enviado']) {
            Notification::make()
                ->title('Aviso enviado')
                ->body(e($paquete->destinatario_nombre . ' · ' . Telefono::corto($paquete->destinatario_telefono)))
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title('No se pudo enviar el aviso')
            ->body(e($envio['motivo'] . (WhatsappBaja::estaDeBaja($paquete->destinatario_telefono)
                ? ' Un administrador lo quita en WhatsApp → «No quieren avisos».'
                : ' Puedes escribirle a mano desde el WhatsApp de la oficina.')))
            ->warning()
            ->persistent()
            ->send();
    }

    /**
     * El título de cada paquete del registro: «Paquete 3 de 35 · María Fernández · B4 · 2 bultos · Frágil». El número
     * dice cuántos van; lo de "Más datos" que no es lo de siempre se ve aunque esa sección esté cerrada.
     */
    public static function tituloDelPaquete(array $estado, string $uuid, Forms\Components\Repeater $component, $livewire, bool $automatico): string
    {
        $uuids = array_keys((array) $component->getState());
        $total = count($uuids);
        $numero = array_search($uuid, $uuids, true);
        $partes = [$total > 1 && $numero !== false ? 'Paquete ' . ($numero + 1) . ' de ' . $total : 'Paquete'];

        $nombre = $automatico ? CasillerosDelRegistro::titulo($uuid, $estado, $livewire) : ($estado['destinatario_nombre'] ?? null);
        $partes[] = filled($nombre) ? $nombre : null;
        // Se ve aunque el paquete esté plegado: viaja a otra sucursal (App\Services\Traslados)
        $partes[] = filled($estado['destino_id'] ?? null) && empty(data_get($livewire, 'data.es_devolucion'))
            ? '→ ' . Sucursales::nombreDe((int) $estado['destino_id'])
            : null;
        // Se envía por flota (App\Services\EnvioAOtroLugar)
        $partes[] = ! empty($estado['se_envia']) && empty(data_get($livewire, 'data.es_devolucion'))
            ? '→ ' . (filled($estado['enviado_a'] ?? null) ? $estado['enviado_a'] : 'otro lugar')
            : null;

        $bultos = (int) ($estado['bultos'] ?? 1);
        $partes[] = $bultos > 1 ? "{$bultos} bultos" : null;
        $partes[] = ! empty($estado['fragil']) ? 'Frágil' : null;
        $partes[] = ($estado['estado_recepcion'] ?? 'buen_estado') !== 'buen_estado'
            ? (self::ESTADOS_RECEPCION[$estado['estado_recepcion']] ?? null)
            : null;
        $partes[] = ! empty($estado['contiene_valores']) ? 'Con valores' : null;

        // De la foto del celular, lo que hay que mirar: se ve aunque el paquete esté plegado
        $partes[] = filled($estado['captura_motivo'] ?? null) ? 'Sin leer: escríbelo'
            : (filled($estado['captura_dudas'] ?? null) ? 'Revisar' : null);

        return implode(' · ', array_filter($partes, fn ($p): bool => filled($p)));
    }

    /** El mismo título, para el celular: sin «Paquete» ni «de 35», que ya dice la barra de abajo, y con la tarifa. */
    public static function tituloCorto(string $titulo, array $estado): string
    {
        $tarifa = $estado['costo_almacenaje'] ?? null;

        return (string) preg_replace('/^Paquete (\d+) de \d+/u', '$1', $titulo)
            . (is_numeric($tarifa) && empty($estado['se_envia']) ? ' · ' . CobroDomicilio::bs((float) $tarifa) : '');
    }

    /** Cuántos paquetes y bultos lleva el recibo que se está registrando: «35 paquetes · 38 bultos». */
    public static function cuentaDelRegistro(mixed $paquetes): string
    {
        $paquetes = array_filter(is_array($paquetes) ? $paquetes : [], 'is_array');
        $cuantos = count($paquetes);
        $bultos = array_sum(array_map(fn (array $p): int => max(1, (int) ($p['bultos'] ?? 1)), $paquetes));

        return ($cuantos === 1 ? '1 paquete' : "{$cuantos} paquetes")
            . ($bultos !== $cuantos ? " · {$bultos} bultos" : '');
    }

    /**
     * Lo que paga el remitente en el formulario de registro, para mostrarlo: cuántos paquetes, de cuántos, y el total de
     * sus tarifas. Al guardar se cobra la tarifa guardada de cada uno (App\Services\PagoRemitente::cobrar).
     *
     * @return array{cuantos: int, de: int, total: float}
     */
    public static function pagoDelRemitente(mixed $paquetes): array
    {
        $paquetes = is_array($paquetes) ? $paquetes : [];
        $pagan = array_filter($paquetes, fn ($p): bool => is_array($p) && (bool) ($p['pago_remitente'] ?? false) && empty($p['se_envia']));

        return [
            'cuantos' => count($pagan),
            'de' => count($paquetes),
            'total' => round(array_sum(array_map(fn (array $p): float => max(0.0, (float) str_replace(',', '.', (string) ($p['costo_almacenaje'] ?? 0))), $pagan)), 2),
        ];
    }

    /**
     * El casillero de un paquete (App\Services\Casilleros).
     *
     * - Al registrar, con el automático encendido: una lista nativa que viene en "Automático: B4" y dice debajo por
     *   qué va ahí. Arriba, los casilleros con lugar; después los otros lugares (PISO) y, al final, los llenos, que se
     *   pueden elegir igual. "Está lleno", al lado, marca el que se muestra y el paquete pasa al siguiente. Es nativa a
     *   propósito: la buscable de Filament se dibuja aparte (wire:ignore) y no cambiaría "Automático: B4" cuando cambia
     *   el reparto.
     * - En Editar, con el mueble armado, se ve pero no se cambia: para eso está "Cambiar casillero", que lo hace en
     *   fila, reimprime el talón y lo anota.
     * - Si no, el campo escrito de siempre.
     */
    protected static function campoCasillero(bool $registro, bool $automatico): Forms\Components\Field
    {
        if ($automatico) {
            return Forms\Components\Select::make('ubicacion')
                ->label('Casillero')
                ->options(fn (Forms\Components\Select $component, $livewire): array => CasillerosDelRegistro::opciones($component, $livewire))
                ->default(Casilleros::AUTOMATICO)
                ->selectablePlaceholder(false)
                ->required()
                ->live()
                // En el celular va en un renglón y sin la explicación, salvo que haya algo que mirar (no queda lugar, está lleno)
                ->extraFieldWrapperAttributes(fn (Forms\Components\Select $component, $livewire): array => [
                    'class' => 'eb-r-casillero' . (CasillerosDelRegistro::hayQueMirar($component, $livewire) ? '' : ' eb-r-casillero--normal'),
                ])
                ->helperText(fn (Forms\Components\Select $component, $livewire): ?string => CasillerosDelRegistro::ayuda($component, $livewire))
                ->rule(fn (Get $get, $livewire): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get, $livewire): void {
                    if (! CasillerosDelRegistro::valido($value, CasillerosDelRegistro::oficinaDe($livewire, ['destino_id' => $get('destino_id')]))) {
                        $fail('Elige un casillero de la lista.');
                    }
                })
                ->validationMessages(['required' => 'Elige un casillero de la lista.'])
                // "A1 está lleno", arriba, en la etiqueta: la lista queda con todo el ancho (en el celular de 360 px se
                // cortaba) y el botón dice qué casillero marca. Lleva ese casillero: un segundo toque rápido, con la
                // pantalla todavía sin cambiar, no marca el siguiente (CasillerosDelRegistro::marcarDesde)
                ->hintAction(fn (Forms\Components\Select $component, $livewire): Forms\Components\Actions\Action => Forms\Components\Actions\Action::make('estaLleno')
                    ->label(fn (): string => (($codigo = CasillerosDelRegistro::mostrado($component, $livewire)) !== null) ? "{$codigo} está lleno" : 'Está lleno')
                    ->icon('heroicon-m-no-symbol')
                    ->color('gray')
                    ->arguments(['codigo' => CasillerosDelRegistro::mostrado($component, $livewire)])
                    ->visible(fn (): bool => CasillerosDelRegistro::mostrado($component, $livewire) !== null)
                    ->action(function (array $arguments, Forms\Components\Select $component, $livewire): void {
                        if (! Permisos::puede(Permisos::CASILLEROS)) {
                            Notification::make()->title('Tu rol no puede hacer eso')->warning()->send();

                            return;
                        }

                        $codigo = is_string($arguments['codigo'] ?? null) ? Casilleros::normalizar($arguments['codigo']) : null;

                        if (! CasillerosDelRegistro::marcarDesde($component, $livewire, $codigo)) {
                            return;
                        }

                        // Si lo habían elegido a mano, vuelve a automático: que el sistema le busque otro
                        if (Casilleros::normalizar((string) $component->getState()) === $codigo) {
                            $component->state(Casilleros::AUTOMATICO);
                        }

                        static::avisarLleno($codigo);
                    }));
        }

        $armados = ! $registro && Casilleros::armados();

        return Forms\Components\TextInput::make('ubicacion')
            ->label('Casillero')
            ->placeholder('Ej: B-12')
            ->required()
            ->disabled($armados)
            ->helperText($armados ? 'Para cambiarlo, usa «Cambiar casillero» en la lista de Paquetes: reimprime el talón y queda anotado.' : null);
    }

    /**
     * "C7 está lleno", con "Deshacer" por si fue sin querer (lo atiende la página: mira el evento casillero-deshacer).
     * En el mueble se marca al guardar el recibo, con los paquetes que quedaron adentro.
     */
    public static function avisarLleno(string $codigo): void
    {
        Notification::make()
            ->title("{$codigo} está lleno")
            ->body('Desde este paquete van a otro casillero. Al guardar el recibo, queda marcado lleno hasta que salga uno de sus paquetes.')
            ->success()
            ->actions([
                AccionDelAviso::make('deshacer')
                    ->label('Deshacer')
                    ->button()
                    ->color('gray')
                    ->dispatch('casillero-deshacer', ['codigo' => $codigo])
                    ->close(),
            ])
            ->send();
    }

    /** ¿El registro es una tanda de un recojo grande (App\Services\RecojosGrandes)? */
    public static function enRecojoGrande(mixed $livewire): bool
    {
        return $livewire instanceof Pages\CreatePackage && $livewire->recojoId !== null;
    }

    public static function form(Form $form): Form
    {
        // El casillero del registro (automático o escrito) queda como estaba al abrir la página: si alguien lo cambia en
        // Ajustes, vale desde el próximo registro (CreatePackage::$casilleroAutomatico)
        $pagina = $form->getLivewire();
        $automatico = $pagina instanceof Pages\CreatePackage && $pagina->casilleroAutomatico;

        return $form
            ->schema([
                Forms\Components\Section::make('Remitente')
                    ->icon('heroicon-o-user-circle')
                    ->extraAttributes($pagina instanceof Pages\CreatePackage ? ['class' => 'eb-r-remitente'] : [])
                    // Una tanda de un recojo grande: el remitente es el del recojo y no se cambia aquí
                    ->description(fn ($livewire): ?string => self::enRecojoGrande($livewire)
                        ? 'Tanda del recojo grande: ' . \App\Services\RecojosGrandes::cuenta($livewire->recojo()) . ' registrados. Solo salen los talones; el comprobante, al terminar el recojo.'
                        : null)
                    ->schema([
                        // En el celular, desde el segundo paquete el remitente queda en un renglón, con «Cambiar»
                        Forms\Components\Placeholder::make('remitente_resumen')
                            ->hiddenLabel()
                            ->visible(fn (string $operation, $livewire): bool => $operation === 'create' && ! self::enRecojoGrande($livewire))
                            ->content(fn () => view('filament.paquetes.remitente-resumen'))
                            ->columnSpanFull(),
                        // La sucursal del paquete (V4, parte 4b; Franz eligió 3A): solo la elige el administrador general
                        // mirando «Todas», con más de una sucursal activa. Los demás registran en la suya, y el general
                        // con una elegida arriba, en esa (Sucursales::paraRegistrar)
                        Forms\Components\Select::make('sucursal_id')
                            ->label('Sucursal')
                            ->helperText('Estás mirando todas las sucursales: elige en cuál estás registrando.')
                            // Con ella se elige el casillero y se ofrece a dónde puede viajar
                            ->live()
                            ->options(fn (): array => \App\Services\Sucursales::activas())
                            ->in(fn (): array => array_keys(\App\Services\Sucursales::activas()))
                            ->required()
                            ->native(true)
                            ->validationMessages(['required' => 'Elige la sucursal del paquete.', 'in' => 'Elige una sucursal de la lista.'])
                            ->visible(fn (string $operation): bool => $operation === 'create' && \App\Services\Sucursales::pideElegir())
                            ->columnSpanFull(),
                        // Devolución a la vendedora (App\Services\DevolucionesVendedora): un cliente deja un producto
                        // para devolvérselo a su vendedora. Sin costo, sin plantilla de WhatsApp y al lugar DEVOLUCIONES
                        Forms\Components\Toggle::make('es_devolucion')
                            ->label('Es una devolución a la vendedora')
                            ->extraFieldWrapperAttributes(fn (Get $get): array => ['class' => 'eb-r-devolucion' . ($get('es_devolucion') ? '' : ' eb-r-sin-ayuda')])
                            ->helperText(fn (Get $get): string => $get('es_devolucion')
                                ? 'Quien lo deja va aquí, de remitente; la vendedora, de destinataria. No cuesta nada, no se le manda la plantilla de WhatsApp y espera en ' . \App\Services\DevolucionesVendedora::LUGAR . '. Después, en Paquetes, «Avisar a la vendedora».'
                                : 'Márcalo si un cliente deja un producto para devolvérselo a su vendedora.')
                            ->visible(fn (string $operation, $livewire): bool => $operation === 'create' && ! self::enRecojoGrande($livewire))
                            ->live()
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('remitente_nombre')
                            ->label(fn (Get $get): string => $get('es_devolucion') ? 'Quien lo deja' : 'Nombre')
                            // Al escribir, los vendedores que coinciden; al elegir uno se llena también su celular
                            // (RemitentesController y public/js/registro.js). Lo que no está en la lista se escribe igual
                            ->extraInputAttributes([
                                'data-eb-remitente' => route('filament.admin.registro.remitentes'),
                                'autocomplete' => 'off',
                            ])
                            ->disabled(fn ($livewire): bool => self::enRecojoGrande($livewire))
                            ->dehydrated()
                            ->required(),
                        Telefono::conPais(Forms\Components\TextInput::make('remitente_telefono'))
                            ->label('Celular')
                            ->disabled(fn ($livewire): bool => self::enRecojoGrande($livewire))
                            ->dehydrated()
                            ->required()
                            ->formatStateUsing(fn (?string $state): ?string => filled($state) ? Telefono::corto($state) : $state)
                            ->rule(Telefono::regla())
                            // Al registrar, un vendedor que anotó sus pedidos en su página: «Traer sus 12 pedidos», al lado
                            ->live(onBlur: true, condition: $pagina instanceof Pages\CreatePackage)
                            ->hintAction(fn (?string $state, string $operation, $livewire): ?FormAction => $operation === 'create'
                                ? Pages\CreatePackage::accionTraerDelRemitente($state, $livewire)
                                : null)
                            ->extraFieldWrapperAttributes($pagina instanceof Pages\CreatePackage ? ['class' => 'eb-r-sin-ayuda'] : [])
                            ->helperText(Telefono::AYUDA),
                    ])
                    ->columns(2),

                // CREAR: uno o varios paquetes en un mismo recibo
                Forms\Components\Section::make('Paquetes')
                    ->icon('heroicon-o-cube')
                    ->extraAttributes(['class' => 'eb-r-paquetes'])
                    ->visibleOn('create')
                    // Cuántos van, a la vista arriba (y en la barra de abajo: CreatePackage::getFormActions)
                    ->description(fn (Get $get): string => self::cuentaDelRegistro($get('paquetes')))
                    ->schema([
                        // Con el celular conectado («Capturar con celulares»): cómo va, arriba de la lista
                        Forms\Components\Placeholder::make('captura_celular')
                            ->hiddenLabel()
                            ->visible(fn ($livewire): bool => $livewire instanceof Pages\CreatePackage && filled($livewire->capturaToken))
                            ->content(fn ($livewire) => view('filament.paquetes.captura-barra', [
                                'token' => (string) $livewire->capturaToken,
                                'url' => route('filament.admin.registro.camara.pc', ['token' => (string) $livewire->capturaToken]),
                            ])),
                        Forms\Components\Repeater::make('paquetes')
                            ->hiddenLabel()
                            ->schema(self::camposPaquete(registro: true, automatico: $automatico))
                            ->columns(2)
                            ->defaultItems(1)
                            ->minItems(1)
                            ->addActionLabel('+ Agregar otro paquete')
                            // Numerado, para saber cuántos van; con el casillero automático, también dónde va
                            // En el celular, más corto: «3 · María Fernández · B4 · Bs 3»
                            ->itemLabel(fn (array $state, string $uuid, $livewire, Forms\Components\Repeater $component): HtmlString => new HtmlString(
                                '<span class="eb-r-pc">' . e($titulo = self::tituloDelPaquete($state, $uuid, $component, $livewire, $automatico)) . '</span>'
                                . '<span class="eb-r-cel">' . e(self::tituloCorto($titulo, $state)) . '</span>'
                            ))
                            // Agregar rápido: el nuevo trae la tarifa del anterior (casi siempre es la misma) y la página
                            // pliega los anteriores y lleva el cursor a su nombre (public/js/registro.js)
                            ->addAction(fn (FormAction $action): FormAction => $action->after(function (Forms\Components\Repeater $component, $livewire): void {
                                $items = (array) $component->getState();
                                $claves = array_keys($items);

                                if (count($claves) >= 2) {
                                    $nuevo = $claves[count($claves) - 1];
                                    $anterior = $items[$claves[count($claves) - 2]] ?? [];

                                    if (filled($anterior['costo_almacenaje'] ?? null)) {
                                        $items[$nuevo]['costo_almacenaje'] = $anterior['costo_almacenaje'];
                                        // Y a dónde va: quien deja varios para la otra sucursal no lo elige uno por uno
                                        $items[$nuevo]['destino_id'] = $anterior['destino_id'] ?? null;
                                        $component->state($items);
                                        CasillerosDelRegistro::olvidar($livewire);
                                    }
                                }

                                $livewire->dispatch('registro-paquete-agregado');
                            }))
                            ->extraAttributes(['class' => 'eb-registro-paquetes'])
                            // Sin «Mover»: el orden de los paquetes de un recibo no importa, y cada botón pesa en cada vuelta
                            ->reorderable(false)
                            ->collapsible(),
                    ]),

                // CREAR: si el remitente paga el almacenaje de algún paquete, cuánto es en total y cómo pagó (una vez por
                // recibo). Entra a la caja al guardar (App\Services\PagoRemitente)
                Forms\Components\Section::make('Pago del remitente')
                    ->icon('heroicon-o-banknotes')
                    ->visible(fn (string $operation, Get $get): bool => $operation === 'create' && self::pagoDelRemitente($get('paquetes'))['cuantos'] > 0)
                    ->schema([
                        Forms\Components\Placeholder::make('pago_remitente_total')
                            ->hiddenLabel()
                            ->content(function (Get $get): string {
                                $pago = self::pagoDelRemitente($get('paquetes'));

                                return 'Cóbrale ahora ' . CobroDomicilio::bs($pago['total'])
                                    . ($pago['de'] > 1 ? ": {$pago['cuantos']} de {$pago['de']} paquetes" : '')
                                    . ' (los primeros ' . config('encarbox.periodo_dias') . ' días de almacenaje).';
                            }),
                        Forms\Components\ToggleButtons::make('pago_remitente_metodo')
                            ->label('Cómo pagó')
                            ->options(self::METODOS_PAGO)
                            ->inline()
                            ->required()
                            ->in(array_keys(self::METODOS_PAGO))
                            ->validationMessages([
                                'required' => 'Elige cómo pagó el remitente.',
                                'in' => 'Elige efectivo o QR.',
                            ]),
                        // Franz (21 de diciembre): «que dé la opción de elegir dónde va el dinero, a qué sucursal». Solo por
                        // los que viajan: lo de uno que se queda entra siempre a la caja de aquí
                        Forms\Components\ToggleButtons::make('pago_remitente_caja')
                            ->label('Lo de los paquetes que viajan, ¿a qué caja entra?')
                            ->options(fn ($livewire): array => [
                                'origen' => 'A la de aquí, ' . Sucursales::nombreDe(CasillerosDelRegistro::origen($livewire)),
                                'destino' => 'A la de la sucursal donde se recoge',
                            ])
                            ->default('origen')
                            ->inline()
                            ->required()
                            ->in(['origen', 'destino'])
                            ->helperText('Si pagó en efectivo, elige la caja donde de verdad va a quedar la plata: así cuadra el cierre.')
                            ->visible(fn (Get $get, $livewire): bool => collect((array) $get('paquetes'))->contains(fn ($p): bool => is_array($p)
                                && ! empty($p['pago_remitente']) && empty($p['se_envia'])
                                && Traslados::destino($p['destino_id'] ?? null, CasillerosDelRegistro::origen($livewire)) !== null)),
                    ]),

                // CREAR: qué recibe el remitente. Los talones no se preguntan: se pegan en los paquetes
                Forms\Components\Section::make('Comprobante del remitente')
                    ->icon('heroicon-o-clipboard-document-list')
                    ->extraAttributes(['class' => 'eb-r-comprobante'])
                    ->description('Los talones de cada paquete se imprimen siempre. Se recuerda lo que elijas para el próximo registro.')
                    ->visible(fn (string $operation, $livewire): bool => $operation === 'create'
                        && ! self::enRecojoGrande($livewire)
                        && (static::seImprimeAlRegistrar() || static::comprobantePorWhatsappDisponible()))
                    ->schema([
                        Forms\Components\Checkbox::make('imprimir_comprobante')
                            ->label('Imprimir el comprobante en la oficina')
                            ->extraFieldWrapperAttributes(['class' => 'eb-r-sin-ayuda'])
                            ->helperText('El ticket que se lleva el remitente. También sirve para archivarlo.')
                            ->default(fn (): bool => OpcionesRegistro::de(auth()->user())['imprimir'])
                            ->visible(fn (): bool => static::seImprimeAlRegistrar()),
                        Forms\Components\Checkbox::make('comprobante_whatsapp')
                            ->label('Enviar el comprobante al remitente por WhatsApp')
                            ->helperText('Le llega el PDF del recibo con todos sus paquetes. Cada envío tiene costo: márcalo cuando el remitente no se lleva el ticket impreso.')
                            ->default(fn (): bool => OpcionesRegistro::de(auth()->user())['whatsapp'])
                            ->visible(fn (Get $get): bool => static::comprobantePorWhatsappDisponible() && ! $get('es_devolucion')),
                    ])
                    ->columns(2),

                // EDITAR: un solo paquete
                Forms\Components\Section::make('Paquete')
                    ->icon('heroicon-o-cube')
                    ->visibleOn('edit')
                    ->schema([
                        Forms\Components\TextInput::make('codigo')
                            ->label('Código')
                            ->disabled()
                            ->extraInputAttributes(['class' => 'eb-mono']),
                        Forms\Components\Select::make('estado')
                            ->options(fn (?Package $record): array => [
                                'pendiente' => 'Pendiente',
                                'entregado' => 'Entregado',
                                'abandonado' => 'Abandonado',
                                'devuelto' => 'Devuelto al remitente',
                            ] + ($record?->enCamino() ? [Package::EN_CAMINO => 'En camino'] : [])
                                + ($record !== null && EnvioAOtroLugar::enviado($record) ? [EnvioAOtroLugar::ESTADO => EnvioAOtroLugar::etiqueta($record)] : []))
                            // En camino a otra sucursal: cambia al recibirlo en Traslados (o con «Se queda aquí»)
                            // Lo enviado a otro lugar tampoco se cambia aquí: tiene su fecha y su cobro
                            ->disabled(fn (?Package $record): bool => $record !== null && ($record->enCamino() || EnvioAOtroLugar::enviado($record)))
                            ->required(),
                        ...self::camposPaquete(),
                    ])
                    ->columns(2),


            ]);
    }

    /**
     * El detalle de un paquete: se abre al tocar su fila en la lista.
     * Lo de la entrega (quién retiró, cuánto se cobró) solo aparece cuando ya se entregó.
     */
    public static function infolist(\Filament\Infolists\Infolist $infolist): \Filament\Infolists\Infolist
    {
        $bs = fn ($state): string => CobroDomicilio::bs((float) $state);
        $celular = fn ($state): string => Telefono::corto($state);

        return $infolist->schema([
            \Filament\Infolists\Components\Section::make('Datos del paquete')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('codigo')->label('Código')->fontFamily(FontFamily::Mono),
                    \Filament\Infolists\Components\TextEntry::make('lote')->label('Recibo')->placeholder('—'),
                    // El mismo nombre y color que en la lista y en el mapa de domicilios
                    \Filament\Infolists\Components\TextEntry::make('situacion')
                        ->label('Estado')
                        ->state(fn (Package $record): string => VistaPaquetes::estado($record)[0])
                        ->badge()
                        ->color(fn (Package $record): string|array => VistaPaquetes::estado($record)[1])
                        ->icon(fn (Package $record): ?string => VistaPaquetes::estado($record)[2]),
                    // Viajó desde otra sucursal (App\Services\Traslados)
                    \Filament\Infolists\Components\TextEntry::make('traslado')
                        ->label('Traslado')
                        ->state(fn (Package $record): string => 'Salió de ' . ($record->sucursalOrigen?->nombre ?? 'otra sucursal')
                            . ($record->salio_at !== null ? ' el ' . $record->salio_at->format('d/m/Y H:i') : '')
                            . ($record->llego_at !== null
                                ? ' y llegó a ' . ($record->sucursal?->nombre ?? 'esta') . ' el ' . $record->llego_at->format('d/m/Y H:i')
                                : ' a ' . ($record->sucursal?->nombre ?? 'otra') . ': todavía no llegó'))
                        ->visible(fn (Package $record): bool => $record->enCamino() || $record->llego_at !== null),
                    \Filament\Infolists\Components\TextEntry::make('descripcion')->label('Descripción'),
                    \Filament\Infolists\Components\TextEntry::make('bultos')->label('Bultos'),
                    \Filament\Infolists\Components\TextEntry::make('ubicacion')->label('Casillero')->fontFamily(FontFamily::Mono)->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('estado_recepcion')
                        ->label('Estado al recibir')
                        ->formatStateUsing(fn($state) => self::ESTADOS_RECEPCION[$state] ?? $state),
                    \Filament\Infolists\Components\TextEntry::make('fragil')
                        ->label('Frágil')
                        ->badge()
                        ->color(fn ($state): string => $state ? 'warning' : 'gray')
                        ->formatStateUsing(fn($state) => $state ? 'Sí' : 'No'),
                    \Filament\Infolists\Components\TextEntry::make('domicilio')
                        ->label('Entrega a domicilio')
                        ->badge()
                        ->color(fn ($state): string => $state ? 'warning' : 'gray')
                        ->formatStateUsing(fn($state) => $state ? 'Sí' : 'No'),
                    \Filament\Infolists\Components\TextEntry::make('domicilio_monto')
                        ->label('Monto del domicilio')
                        ->formatStateUsing($bs)
                        ->placeholder('Sin fijar')
                        ->visible(fn($record) => (bool) $record->domicilio),
                    \Filament\Infolists\Components\TextEntry::make('domicilio_direccion')
                        ->label('Dirección de entrega')
                        ->placeholder('—')
                        ->columnSpanFull()
                        ->visible(fn($record) => (bool) $record->domicilio),
                    // Pagó la entrega a domicilio y prefirió recogerlo en la oficina (App\Services\DevolucionDomicilio)
                    \Filament\Infolists\Components\TextEntry::make('devolucion')
                        ->label('Devolución del domicilio')
                        ->state(fn (Package $record): ?string => DevolucionDomicilio::resumen($record))
                        ->color(fn (Package $record): ?string => DevolucionDomicilio::pendiente($record) !== null ? 'warning' : null)
                        ->columnSpanFull()
                        ->visible(fn (Package $record): bool => $record->devolucion_pedida_at !== null),
                    \Filament\Infolists\Components\TextEntry::make('costo_almacenaje')
                        ->label('Tarifa de almacenaje')
                        ->formatStateUsing(fn ($state): string => $bs($state) . ' por cada ' . config('encarbox.periodo_dias') . ' días'),
                    // Lo pagó el remitente al dejarlo (App\Services\PagoRemitente)
                    \Filament\Infolists\Components\TextEntry::make('remitente_pago')
                        ->label('Almacenaje pagado')
                        ->state(fn (Package $record): string => 'Lo pagó el remitente al dejarlo: ' . PagoRemitente::texto($record)
                            . ' (los primeros ' . config('encarbox.periodo_dias') . ' días)')
                        ->color('success')
                        ->visible(fn (Package $record): bool => PagoRemitente::pagado($record)),
                    \Filament\Infolists\Components\IconEntry::make('contiene_valores')->label('Contiene valores')->boolean(),
                    \Filament\Infolists\Components\TextEntry::make('valor_declarado')->label('Valor declarado')->formatStateUsing($bs)->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('observaciones')->label('Observaciones')->placeholder('—'),
                ])->columns(2),

            \Filament\Infolists\Components\Section::make('Remitente')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('remitente_nombre')->label('Nombre'),
                    \Filament\Infolists\Components\TextEntry::make('remitente_telefono')->label('Celular')->formatStateUsing($celular),
                ])->columns(3),

            \Filament\Infolists\Components\Section::make('Destinatario')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('destinatario_nombre')->label('Nombre'),
                    \Filament\Infolists\Components\TextEntry::make('destinatario_telefono')->label('Celular')->formatStateUsing($celular),
                    \Filament\Infolists\Components\TextEntry::make('destinatario_ci')->label('Carnet')->placeholder('—'),
                ])->columns(3),

            \Filament\Infolists\Components\Section::make('Registro')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('created_at')->label('Registrado el')->dateTime('d/m/Y H:i'),
                    \Filament\Infolists\Components\TextEntry::make('registradoPor.name')->label('Registrado por'),
                    // El recordatorio de los 7 días sin recoger (App\Services\PaquetesSinRecoger): si ya se le
                    // escribió, quién y cuándo; si todavía no, que falta. Antes de los 7 días no aparece
                    \Filament\Infolists\Components\TextEntry::make('recordatorio')
                        ->label('Recordatorio por WhatsApp')
                        ->state(fn (Package $record): ?string => PaquetesSinRecoger::escrito($record, conHora: true)
                            ?? (PaquetesSinRecoger::falta($record) ? 'Todavía no se le escribió' : null))
                        ->color(fn (Package $record): ?string => PaquetesSinRecoger::falta($record) ? 'danger' : null)
                        ->columnSpanFull()
                        ->visible(fn (Package $record): bool => $record->recordatorio_at !== null || PaquetesSinRecoger::falta($record)),
                    // El aviso de los 30 días al remitente (App\Services\PlazoCustodia) y, 15 días después, el abandono
                    \Filament\Infolists\Components\TextEntry::make('aviso_plazo')
                        ->label('Aviso al remitente (' . PlazoCustodia::dias() . ' días)')
                        ->state(fn (Package $record): ?string => collect([
                            PlazoCustodia::avisado($record, conHora: true)
                                ? PlazoCustodia::avisado($record, conHora: true) . ($record->avisoVendedorPor ? ' (' . $record->avisoVendedorPor->name . ')' : '')
                                : (PlazoCustodia::faltaAvisar($record) ? 'Todavía no se le avisó' : null),
                            PlazoCustodia::textoAbandono($record),
                            $record->estado === 'abandonado' && $record->abandonado_at
                                ? 'Se dio por abandonado el ' . PlazoCustodia::fecha($record->abandonado_at)
                                : null,
                        ])->filter()->implode('. ') ?: null)
                        ->color(fn (Package $record): ?string => PlazoCustodia::faltaAvisar($record) ? 'danger' : null)
                        ->columnSpanFull()
                        ->visible(fn (Package $record): bool => $record->aviso_vendedor_at !== null || PlazoCustodia::faltaAvisar($record)),
                ])->columns(2),

            \Filament\Infolists\Components\Section::make('Entrega')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('fecha_entrega')->label('Entregado el')->dateTime('d/m/Y H:i')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('entregadoPor.name')->label('Entregado por')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('retirado_por')->label('Retiró')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('retirado_por_ci')->label('Carnet de quien retiró')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('dias_almacenaje')->label('Días de almacenaje')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('recargo_calculado')->label('Almacenaje calculado')->formatStateUsing($bs)->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('recargo_cobrado')->label('Almacenaje cobrado')->formatStateUsing($bs)->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('recargo_motivo')->label('Motivo del cambio de monto')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('domicilio_repartidor')->label('Quién lo llevó (domicilio)')->placeholder('—'),
                    // La ubicación del celular al confirmar la entrega, comparada con la del cliente. Abre Google Maps
                    \Filament\Infolists\Components\TextEntry::make('lugar_entrega')
                        ->label('Dónde se entregó')
                        ->state(fn (Package $record): ?string => LugarDeEntrega::de($record)['texto'] ?? null)
                        ->url(fn (Package $record): ?string => LugarDeEntrega::de($record)['mapa'] ?? null, shouldOpenInNewTab: true)
                        ->icon('heroicon-m-map-pin')
                        ->color(fn (Package $record): string => (LugarDeEntrega::de($record)['lejos'] ?? false) ? 'danger' : 'primary')
                        ->visible(fn (Package $record): bool => LugarDeEntrega::de($record) !== null),
                    \Filament\Infolists\Components\TextEntry::make('metodo_pago_entrega')
                        ->label('Cobro en la entrega con')
                        ->formatStateUsing(fn($state) => self::METODOS_PAGO[$state] ?? $state)
                        ->placeholder('—'),
                ])
                ->columns(2)
                ->visible(fn (Package $record): bool => $record->estado === 'entregado'),

            // Devuelto al remitente (App\Services\DevolucionRemitente): cuándo, quién, por qué y lo que se cobró
            \Filament\Infolists\Components\Section::make('Devuelto al remitente')
                ->icon('heroicon-o-arrow-uturn-left')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('devuelto_resumen')
                        ->hiddenLabel()
                        ->state(fn (Package $record): ?string => DevolucionRemitente::resumen($record))
                        ->columnSpanFull(),
                    \Filament\Infolists\Components\TextEntry::make('devuelto_motivo')->label('Por qué')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('retirado_por')->label('Lo recibió')->placeholder('—'),
                ])
                ->columns(2)
                ->visible(fn (Package $record): bool => $record->estado === 'devuelto'),

            // Enviado a otro lugar (App\Services\EnvioAOtroLugar): a dónde, con quién, la guía y lo que se cobró
            \Filament\Infolists\Components\Section::make('Enviado a otro lugar')
                ->icon('heroicon-o-paper-airplane')
                ->schema([
                    \Filament\Infolists\Components\TextEntry::make('envio_resumen')
                        ->hiddenLabel()
                        ->state(fn (Package $record): string => EnvioAOtroLugar::resumen($record))
                        ->columnSpanFull(),
                    \Filament\Infolists\Components\TextEntry::make('entregadoPor.name')->label('Lo envió')->placeholder('—'),
                    \Filament\Infolists\Components\TextEntry::make('envio_cobro')
                        ->label('Almacenaje')
                        ->state(fn (Package $record): string => DevolucionRemitente::textoCobro((float) $record->enviado_cobro, $record->enviado_metodo)),
                ])
                ->columns(2)
                ->visible(fn (Package $record): bool => EnvioAOtroLugar::enviado($record)),

            // Los problemas anotados con el paquete (App\Services\Incidencias), el más nuevo primero
            \Filament\Infolists\Components\Section::make('Incidencias')
                ->schema([
                    \Filament\Infolists\Components\RepeatableEntry::make('incidencias')
                        ->hiddenLabel()
                        ->schema(IncidenciaResource::entradas())
                        ->columns(2),
                ])
                ->visible(fn (Package $record): bool => $record->incidencias()->exists()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::tabla($table, VistaPaquetes::TODOS);
    }

    /**
     * La tabla de una sección de la lista de paquetes (ver App\Support\VistaPaquetes).
     *
     * Todas comparten código, destinatario y acciones. Cada sección muestra además lo que ahí
     * hace falta (los días en la oficina, la dirección en los domicilios, quién recibió en los
     * entregados) y deja fuera lo que no dice nada, para que la tabla entre en la pantalla.
     * Los textos largos (nombre, descripción, dirección) bajan de línea en vez de ensancharla.
     *
     * En el celular la tabla no entra de ninguna forma: con $tarjetas cada paquete se muestra como
     * una tarjeta (ver tarjeta()), con los mismos filtros, la misma búsqueda y las mismas acciones.
     * Lo decide la página que la muestra (ListPackages), según la pantalla.
     */
    public static function tabla(Table $table, string $vista, bool $tarjetas = false): Table
    {
        $en = fn (string ...$vistas): bool => in_array($vista, $vistas, true);
        $plazo = (int) config('encarbox.sitio.plazo_custodia_dias', 30);
        [$vacioTitulo, $vacioTexto] = VistaPaquetes::dato($vista, 'vacio');
        // Con el mueble armado (App\Services\Casilleros): "Cambiar casillero" y el filtro exacto. Se pregunta una vez, no
        // en cada fila
        $armados = Casilleros::armados();

        $tabla = $table
            ->modifyQueryUsing(fn (Builder $query) => VistaPaquetes::filtrar($query, $vista)
                ->with(['sucursal:id,nombre', 'registradoPor:id,name', 'entregadoPor:id,name', 'repartidor:id,name', 'recordatorioPor:id,name', 'solicitudes']))
            ->columns([
                Tables\Columns\TextColumn::make('codigo')
                    ->label('Código')
                    ->description(fn (Package $record): ?string => $record->lote)
                    ->searchable(['codigo', 'lote'])
                    ->fontFamily(FontFamily::Mono)
                    ->badge()
                    ->color('gray')
                    ->extraAttributes(['class' => 'eb-code-badge'])
                    ->copyable()
                    ->copyMessage('Código copiado'),

                // Debajo del celular, mientras el paquete espera en la oficina: si ya se le escribió a los 7 días
                Tables\Columns\TextColumn::make('destinatario_nombre')
                    ->label('Destinatario')
                    ->description(fn (Package $record): string|HtmlString => static::celularYRecordatorio($record))
                    ->weight(FontWeight::Medium)
                    ->wrap()
                    ->extraAttributes(['style' => 'min-width: 11rem'])
                    ->searchable(['destinatario_nombre', 'destinatario_telefono']),

                // Donde la dirección ocupa su lugar queda escondida, pero la búsqueda la sigue mirando
                Tables\Columns\TextColumn::make('descripcion')
                    ->label('Paquete')
                    ->description(fn (Package $record): string => static::resumen($record))
                    ->wrap()
                    ->lineClamp(2)
                    ->extraAttributes(['style' => 'min-width: 9rem'])
                    ->searchable(['descripcion', 'remitente_nombre', 'remitente_telefono'])
                    ->toggleable(isToggledHiddenByDefault: $en(VistaPaquetes::DOMICILIO, VistaPaquetes::EN_RUTA)),

                Tables\Columns\TextColumn::make('domicilio_direccion')
                    ->label('Dirección')
                    ->wrap()
                    ->lineClamp(2)
                    ->extraAttributes(['style' => 'min-width: 11rem'])
                    ->placeholder('Sin dirección')
                    ->searchable()
                    ->visible($en(VistaPaquetes::DOMICILIO, VistaPaquetes::EN_RUTA)),

                // Igual que en el mapa: el usuario asignado o, en un domicilio viejo, el nombre anotado a mano
                Tables\Columns\TextColumn::make('repartidor.name')
                    ->label('Repartidor')
                    ->state(fn (Package $record): ?string => $record->repartidor?->name ?? $record->domicilio_repartidor)
                    ->placeholder('Sin asignar')
                    ->visible($en(VistaPaquetes::EN_RUTA)),

                Tables\Columns\TextColumn::make('ubicacion')
                    ->label('Casillero')
                    ->fontFamily(FontFamily::Mono)
                    ->weight(FontWeight::SemiBold)
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: $en(VistaPaquetes::EN_RUTA, VistaPaquetes::ENTREGADOS)),

                Tables\Columns\TextColumn::make('situacion')
                    ->label('Estado')
                    ->state(fn (Package $record): string => VistaPaquetes::estado($record)[0])
                    ->description(fn (Package $record): ?string => VistaPaquetes::entrega($record))
                    ->badge()
                    ->color(fn (Package $record): string|array => VistaPaquetes::estado($record)[1])
                    ->icon(fn (Package $record): ?string => VistaPaquetes::estado($record)[2])
                    ->visible($en(VistaPaquetes::TODOS, VistaPaquetes::DOMICILIO)),

                // Se ordena por la fecha de registro, al revés: más días es más antiguo
                Tables\Columns\TextColumn::make('dias_custodia')
                    ->label('Días')
                    ->state(fn (Package $record): ?int => $record->estado === 'pendiente' ? $record->diasAlmacenaje() : null)
                    ->placeholder('—')
                    ->badge()
                    ->color(fn ($state): string => $state > $plazo ? 'danger' : ($state > 7 ? 'warning' : 'gray'))
                    ->tooltip('Días que lleva guardado')
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy('created_at', $direction === 'asc' ? 'desc' : 'asc'))
                    ->visible($en(VistaPaquetes::OFICINA, VistaPaquetes::DOMICILIO))
                    ->toggleable(isToggledHiddenByDefault: $en(VistaPaquetes::DOMICILIO)),

                // Lo mismo que cobra "Entregar paquete": la tarifa por cada período empezado
                Tables\Columns\TextColumn::make('almacenaje_hoy')
                    ->label('A cobrar hoy')
                    ->state(fn (Package $record): string => CobroDomicilio::bs(
                        max(0.0, round($record->almacenajeTotal() - (float) $record->almacenaje_pagado, 2))
                    ))
                    // Debajo, los períodos; y si pagó la entrega a domicilio y lo recoge aquí, lo que hay que
                    // devolverle al entregarlo (App\Services\DevolucionDomicilio)
                    ->description(function (Package $record): string|HtmlString {
                        $periodos = $record->periodosAlmacenaje() === 1 ? '1 período' : $record->periodosAlmacenaje() . ' períodos';
                        // Por el paro del transporte, una sola tarifa (encarbox.almacenaje_una_tarifa_hasta)
                        $periodos .= $record->unaTarifaPorElParo() ? ' · por el paro' : '';
                        // Lo pagó el remitente al dejarlo (App\Services\PagoRemitente): ya cuenta en lo de arriba
                        $periodos .= PagoRemitente::pagado($record) ? ' · lo pagó el remitente' : '';
                        $devolver = DevolucionDomicilio::pendiente($record);

                        return $devolver !== null
                            ? new HtmlString(e($periodos) . '<br><span class="eb-devolver">Devolverle ' . e(CobroDomicilio::bs($devolver)) . '</span>')
                            : $periodos;
                    })
                    ->fontFamily(FontFamily::Mono)
                    ->tooltip('Almacenaje si lo retiran hoy')
                    ->visible($en(VistaPaquetes::OFICINA)),

                Tables\Columns\TextColumn::make('domicilio_monto')
                    ->label('Monto')
                    ->tooltip('Monto del domicilio')
                    ->formatStateUsing(fn ($state): string => CobroDomicilio::bs((float) $state))
                    ->placeholder('Sin fijar')
                    ->fontFamily(FontFamily::Mono)
                    ->visible($en(VistaPaquetes::DOMICILIO, VistaPaquetes::EN_RUTA)),

                Tables\Columns\TextColumn::make('costo_almacenaje')
                    ->label('Tarifa')
                    ->formatStateUsing(fn ($state): string => CobroDomicilio::bs((float) $state))
                    ->fontFamily(FontFamily::Mono)
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Registrado')
                    ->description(fn (Package $record): string => $record->created_at->format('H:i')
                        . ($record->registradoPor ? ' · ' . $record->registradoPor->name : ''))
                    ->date('d/m/Y')
                    ->sortable()
                    // En las secciones, los días o la fecha de entrega ya dicen lo mismo: queda para quien la quiera ver
                    ->toggleable(isToggledHiddenByDefault: ! $en(VistaPaquetes::TODOS)),

                Tables\Columns\TextColumn::make('fecha_entrega')
                    ->label('Entregado')
                    ->description(fn (Package $record): string => match (true) {
                        $record->estado === 'devuelto' => 'Devuelto al remitente',
                        EnvioAOtroLugar::enviado($record) => EnvioAOtroLugar::etiqueta($record),
                        (bool) $record->domicilio => 'A domicilio',
                        default => 'En oficina',
                    }
                        . ($record->entregadoPor ? ' · ' . $record->entregadoPor->name : ''))
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->visible($en(VistaPaquetes::ENTREGADOS)),

                Tables\Columns\TextColumn::make('retirado_por')
                    ->label('Recibió')
                    ->placeholder('—')
                    ->wrap()
                    ->extraAttributes(['style' => 'min-width: 8rem'])
                    ->visible($en(VistaPaquetes::ENTREGADOS)),

                Tables\Columns\TextColumn::make('dias_almacenaje')
                    ->label('Días')
                    ->placeholder('—')
                    ->tooltip('Días que estuvo guardado')
                    ->visible($en(VistaPaquetes::ENTREGADOS)),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('estado')
                    ->options([
                        'pendiente' => 'Pendiente',
                        'entregado' => 'Entregado',
                        'abandonado' => 'Abandonado',
                        'devuelto' => 'Devuelto al remitente',
                        Package::EN_CAMINO => 'En camino a otra sucursal',
                        EnvioAOtroLugar::ESTADO => 'Enviado a otro lugar',
                    ])
                    ->visible($en(VistaPaquetes::TODOS)),

                // En Entregados van también los devueltos al remitente (App\Services\DevolucionRemitente), con su marca
                Tables\Filters\Filter::make('devueltos')
                    ->label('Solo devueltos al remitente')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('estado', 'devuelto'))
                    ->visible($en(VistaPaquetes::ENTREGADOS)),

                // Y los que se enviaron por flota (App\Services\EnvioAOtroLugar)
                Tables\Filters\Filter::make('enviados')
                    ->label('Solo enviados a otro lugar')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('estado', EnvioAOtroLugar::ESTADO))
                    ->visible($en(VistaPaquetes::ENTREGADOS)),

                // Los que cumplieron el plazo de custodia (App\Services\PlazoCustodia), contados como los 7 días: en Retiro
                // en oficina, los que tienen «Avisar al remitente» o ya se le avisó. Lo enciende también el botón de arriba
                // Las devoluciones a la vendedora (App\Services\DevolucionesVendedora)
                Tables\Filters\Filter::make('devoluciones_vendedora')
                    ->label('Solo devoluciones a la vendedora')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('devolucion_vendedora', true)),
                // Lo que pidió su vendedora y nadie respondió (App\Services\SolicitudesPaquete)
                Tables\Filters\Filter::make('pide_vendedora')
                    ->label('La vendedora pidió algo')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => SolicitudesPaquete::filtrar($query))
                    ->visible($en(VistaPaquetes::TODOS, VistaPaquetes::OFICINA, VistaPaquetes::DOMICILIO)),
                Tables\Filters\Filter::make('vencidos')
                    ->label("{$plazo} días o más")
                    ->toggle()
                    ->query(fn ($query) => $query
                        ->where('estado', 'pendiente')
                        ->almacenajeDesdeAntesDe(PlazoCustodia::limite()))
                    ->visible($en(VistaPaquetes::TODOS, VistaPaquetes::OFICINA, VistaPaquetes::DOMICILIO)),

                // Los que ya cumplieron los 7 días del recordatorio (App\Services\PaquetesSinRecoger), se les haya
                // escrito o no: a los que falta escribirles les queda el botón "Escribirle". Lo enciende también
                // el botón de arriba de la página (ListPackages)
                Tables\Filters\Filter::make('sin_recoger')
                    ->label(PaquetesSinRecoger::DIAS . ' días o más')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => PaquetesSinRecoger::filtrar($query))
                    ->visible($en(VistaPaquetes::OFICINA)),

                // Con una promoción encendida (App\Services\Promociones): los que esperan en la oficina y todavía no se
                // les ofreció. Lo enciende también el botón de arriba de la página (ListPackages)
                Tables\Filters\Filter::make('sin_ofrecer')
                    ->label('Falta ofrecer la promoción')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => ($promocion = Promociones::activa()) !== null ? Promociones::faltan($query, $promocion) : $query)
                    ->visible($en(VistaPaquetes::OFICINA) && Promociones::activa() !== null),

                Tables\Filters\TernaryFilter::make('domicilio')
                    ->label('Domicilio')
                    ->placeholder('Todos')
                    ->trueLabel('Solo a domicilio')
                    ->falseLabel('Solo en oficina')
                    ->visible($en(VistaPaquetes::TODOS, VistaPaquetes::ENTREGADOS)),

                // Lo que hay en un casillero, exacto: la búsqueda de arriba con "B1" trae también B10 a B13
                Tables\Filters\SelectFilter::make('casillero')
                    ->label('Casillero')
                    ->options(fn (): array => \App\Models\Casillero::query()
                        ->orderByRaw("CASE WHEN tipo = 'casillero' THEN 0 ELSE 1 END")
                        ->orderBy('fila')->orderBy('columna')->orderBy('orden')->orderBy('codigo')
                        ->pluck('codigo', 'codigo')
                        ->all())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('ubicacion', $data['value'])
                        : $query)
                    ->visible($armados && $en(VistaPaquetes::TODOS, VistaPaquetes::OFICINA, VistaPaquetes::DOMICILIO)),

                // En "Entregados" las fechas son las de la entrega; en las demás, las del registro
                Tables\Filters\Filter::make('rango_fechas')
                    ->label('Rango de fechas')
                    ->form([
                        Forms\Components\DatePicker::make('desde')
                            ->label($en(VistaPaquetes::ENTREGADOS) ? 'Entregado desde' : 'Registrado desde'),
                        Forms\Components\DatePicker::make('hasta')
                            ->label($en(VistaPaquetes::ENTREGADOS) ? 'Entregado hasta' : 'Registrado hasta'),
                    ])
                    ->query(function (Builder $query, array $data) use ($en): Builder {
                        if (! $en(VistaPaquetes::ENTREGADOS)) {
                            return $query->entreFechas($data['desde'] ?? null, $data['hasta'] ?? null);
                        }

                        return $query
                            ->when($data['desde'] ?? null, fn (Builder $q, $desde) => $q->where('fecha_entrega', '>=', Carbon::parse($desde)->startOfDay()))
                            ->when($data['hasta'] ?? null, fn (Builder $q, $hasta) => $q->where('fecha_entrega', '<=', Carbon::parse($hasta)->endOfDay()));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicadores = [];

                        if ($data['desde'] ?? null) {
                            $indicadores[] = 'Desde: ' . Carbon::parse($data['desde'])->format('d/m/Y');
                        }

                        if ($data['hasta'] ?? null) {
                            $indicadores[] = 'Hasta: ' . Carbon::parse($data['hasta'])->format('d/m/Y');
                        }

                        return $indicadores;
                    })
                    ->visible(! $en(VistaPaquetes::EN_RUTA)),
            ])
            ->actions([
                // Abre "Entregar paquete" con este paquete ya cargado, sin volver a escribir el código
                Tables\Actions\Action::make('entregar')
                    ->label('Entregar')
                    ->visible(fn (Package $record): bool => $record->estado === 'pendiente')
                    ->url(fn (Package $record): string => EntregaPaquete::getUrl(['paquete' => $record->id])),

                // Enviar a domicilio a mano (App\Services\DomicilioAMano): el cliente llamó y mandó su ubicación
                Tables\Actions\Action::make('enviarADomicilio')
                    ->label('Enviar a domicilio')
                    ->icon('heroicon-o-map-pin')
                    ->visible(fn (Package $record): bool => \App\Services\DomicilioAMano::sePuede($record))
                    ->url(fn (Package $record): string => \App\Filament\Pages\EnviarADomicilio::getUrl(['paquete' => $record->id])),

                // Lo que pidió su vendedora: corregir el celular o que se lo devuelvan
                static::accionSolicitud(SolicitudPaquete::CELULAR),
                static::accionSolicitud(SolicitudPaquete::DEVOLVER),

                static::accionEscribirle(),

                // Una devolución a la vendedora: avisarle desde el WhatsApp de la oficina (App\Services\DevolucionesVendedora)
                static::accionAvisarVendedora(),

                // Con una promoción encendida (App\Services\Promociones): ofrecérsela a los que esperan en la oficina
                static::accionOfrecerPromocion($tarjetas),

                // Cumplió los 30 días: un mensaje al remitente con todos sus paquetes así (App\Services\PlazoCustodia)
                AccionAvisoPlazo::paraPaquete(),

                // El resto va en un menú: en fila, seis acciones no entraban en la pantalla
                Tables\Actions\ActionGroup::make([
                    // Panel lateral con el detalle. Sin el foco automático la ventana se abría mostrando el final.
                    Tables\Actions\ViewAction::make()
                        ->label('Detalle')
                        ->modalHeading(fn (Package $record): string => 'Paquete ' . $record->codigo)
                        ->modalWidth(MaxWidth::TwoExtraLarge)
                        ->modalAutofocus(false)
                        ->slideOver(),

                    // Todo lo de su destinatario (App\Filament\Pages\FichaCliente, 3 de diciembre)
                    Tables\Actions\Action::make('ficha_cliente')
                        ->label('Ficha del cliente')
                        ->icon('heroicon-o-user')
                        ->visible(fn (Package $record): bool => \App\Filament\Pages\FichaCliente::canAccess() && filled($record->destinatario_telefono))
                        ->url(fn (Package $record): ?string => \App\Filament\Pages\FichaCliente::urlDe($record->destinatario_telefono)),

                    // Un problema con el paquete (App\Services\Incidencias): queda abierto en Incidencias hasta que un
                    // administrador anota cómo se resolvió
                    Tables\Actions\Action::make('anotar_incidencia')
                        ->label('Anotar incidencia')
                        ->icon('heroicon-o-exclamation-triangle')
                        ->visible(fn (Package $record): bool => Permisos::puedeAnotarIncidencia($record))
                        ->authorize(fn (Package $record): bool => Permisos::puedeAnotarIncidencia($record))
                        ->modalHeading('Anotar incidencia')
                        ->modalDescription(fn (Package $record): string => $record->codigo . ' · ' . $record->destinatario_nombre)
                        ->modalWidth(MaxWidth::ExtraLarge)
                        ->form(IncidenciaResource::campos())
                        ->modalSubmitActionLabel('Anotar incidencia')
                        ->action(function (Package $record, array $data, Tables\Actions\Action $action): void {
                            // Si no se pudo (el aviso dice por qué), la ventana queda abierta con lo escrito
                            if (IncidenciaResource::anotarDesdeFormulario($record, $data) === null) {
                                $action->halt();
                            }
                        }),

                    Tables\Actions\Action::make('ver_ticket')
                        ->label('Ver ticket')
                        ->icon('heroicon-o-document')
                        ->url(fn(Package $record) => route('ticket.show', $record))
                        ->openUrlInNewTab(),

                    // El recibo completo del remitente: un PDF con el destinatario, el celular y el código de cada paquete
                    Tables\Actions\Action::make('ver_comprobante')
                        ->label('Ver comprobante')
                        ->icon('heroicon-o-clipboard-document-list')
                        ->url(fn (Package $record): string => route('filament.admin.paquete.comprobante-remitente', ['paquete' => $record->id]))
                        ->openUrlInNewTab(),

                    static::accionAvisoOtraVez(),

                    // Solo con la API oficial de WhatsApp encendida. Al registrar sale solo; esto es para reenviarlo.
                    Tables\Actions\Action::make('enviar_comprobante')
                        ->label('Enviar comprobante')
                        ->icon('heroicon-o-paper-airplane')
                        ->color('gray')
                        ->visible(fn (): bool => (bool) config('encarbox.whatsapp_api_enabled'))
                        ->requiresConfirmation()
                        ->modalIcon('heroicon-o-paper-airplane')
                        ->modalHeading('Enviar el comprobante al remitente')
                        ->modalDescription(fn (Package $record): string => static::resumenComprobante($record))
                        ->modalSubmitActionLabel('Enviar por WhatsApp')
                        ->action(function (Package $record): void {
                            $envio = app(AvisosWhatsapp::class)->enviarComprobante($record);

                            if ($envio['enviado']) {
                                Notification::make()
                                    ->title('Comprobante enviado al remitente')
                                    ->body($record->remitente_nombre . ' · ' . Telefono::corto($record->remitente_telefono))
                                    ->success()
                                    ->send();

                                return;
                            }

                            Notification::make()
                                ->title('No se pudo enviar el comprobante')
                                ->body($envio['motivo'] . ' Puedes abrirlo con "Ver comprobante" y enviárselo a mano.')
                                ->warning()
                                ->persistent()
                                ->send();
                        }),

                    Tables\Actions\Action::make('reimprimir')
                        ->label('Reimprimir')
                        ->icon('heroicon-o-printer')
                        ->color('gray')
                        ->modalHeading('Reimprimir')
                        ->modalSubmitActionLabel('Imprimir')
                        ->form([
                            Forms\Components\Radio::make('que')
                                ->label('¿Qué quieres imprimir?')
                                ->options([
                                    'ticket' => 'Solo el ticket del remitente (todo el recibo)',
                                    'todo' => 'Ticket del remitente y talones de todo el recibo',
                                    'talones' => 'Solo los talones de ESTE paquete',
                                ])
                                ->default('ticket')
                                ->required(),
                        ])
                        ->action(function (Package $record, array $data) {
                            try {
                                $recibo = TicketTermico::paquetesDelRecibo($record);

                                match ($data['que']) {
                                    'todo' => TicketTermico::imprimir($recibo),
                                    'ticket' => TicketTermico::imprimir($recibo, conTalones: false),
                                    'talones' => TicketTermico::imprimir(collect([$record]), conTalones: true, conRecibo: false),
                                };

                                logger()->info('Reimpresion de tickets', [
                                    'usuario' => auth()->id(),
                                    'paquete' => $record->id,
                                    'que' => $data['que'],
                                ]);

                                Notification::make()
                                    ->title('Enviado a la impresora')
                                    ->success()
                                    ->send();
                            } catch (\Throwable $e) {
                                report($e);

                                Notification::make()
                                    ->title('No se pudo imprimir')
                                    ->body('Revisa que la impresora esté encendida y con papel.')
                                    ->danger()
                                    ->send();
                            }
                        }),

                    // Pasarlo a otro casillero (App\Support\CambiarCasillero): propone uno, marca de paso el de antes
                    // como lleno y reimprime el talón, que dice el casillero. También en la pantalla Casilleros
                    Tables\Actions\Action::make('cambiar_casillero')
                        ->label('Cambiar casillero')
                        ->icon('heroicon-o-arrows-right-left')
                        ->color('gray')
                        ->visible(fn (Package $record): bool => CambiarCasillero::puede($record, $armados))
                        // Con $armados de este mismo pedido: si no, eran 2 consultas por fila. Guardar lo vuelve a revisar
                        ->authorize(fn (Package $record): bool => CambiarCasillero::puede($record, $armados))
                        ->modalHeading('Cambiar casillero')
                        ->modalDescription(fn (Package $record): string => $record->codigo . ' · ' . $record->destinatario_nombre)
                        ->modalWidth(MaxWidth::Medium)
                        ->form(fn (Package $record): array => CambiarCasillero::campos($record))
                        ->modalSubmitActionLabel('Guardar')
                        ->action(function (Package $record, array $data, Tables\Actions\Action $action): void {
                            if (! CambiarCasillero::guardar($record, $data)) {
                                $action->halt();
                            }
                        }),

                    static::accionMandar(),

                    // Eligió recogerlo en la oficina con la entrega pagada (App\Services\DevolucionDomicilio) y cambió de
                    // idea, o tocó "Sí, lo recojo" sin querer: vuelve al mapa, ya pagado. Es parte de cobrar
                    Tables\Actions\Action::make('volver_domicilio')
                        ->label('Volver a domicilio')
                        ->icon('heroicon-o-truck')
                        ->color('gray')
                        ->visible(fn (Package $record): bool => Permisos::puede(Permisos::COBRAR) && DevolucionDomicilio::puedeVolverADomicilio($record))
                        ->authorize(fn (): bool => Permisos::puede(Permisos::COBRAR))
                        ->requiresConfirmation()
                        ->modalIcon('heroicon-o-truck')
                        ->modalHeading('Volver a domicilio')
                        ->modalDescription('La entrega a domicilio ya está pagada: vuelve al Mapa de domicilios como "Por entregar", sin día y sin repartidor. Asígnale uno y avísale al cliente qué día se lo llevan. Ya no hay que devolverle nada.')
                        ->modalSubmitActionLabel('Volver a domicilio')
                        ->action(function (Package $record): void {
                            if (! DevolucionDomicilio::volverADomicilio($record)) {
                                Notification::make()
                                    ->title('Este paquete ya no se puede volver a domicilio')
                                    ->warning()
                                    ->send();

                                return;
                            }

                            Notification::make()
                                ->title('Volvió a domicilio')
                                ->body('Está en el Mapa de domicilios, ya pagado y sin repartidor.')
                                ->success()
                                ->send();
                        }),

                    // El pago del remitente marcado por error (App\Services\PagoRemitente::quitar): solo el administrador,
                    // mientras espera y sin un domicilio cobrado. En la caja va un ajuste en negativo
                    Tables\Actions\Action::make('quitar_pago_remitente')
                        ->label('Quitar el pago del remitente')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->visible(fn (Package $record): bool => Permisos::esAdmin() && PagoRemitente::sePuedeQuitar($record))
                        ->requiresConfirmation()
                        ->modalHeading('¿Quitar el pago del remitente?')
                        ->modalDescription(fn (Package $record): string => 'Para cuando se marcó por error. En la caja va un ajuste de -'
                            . PagoRemitente::texto($record) . ', y el almacenaje lo paga el destinatario al retirar. Queda en la bitácora.')
                        ->modalSubmitActionLabel('Quitar el pago')
                        ->action(function (Package $record): void {
                            abort_unless(Permisos::esAdmin(), 403);

                            if (! PagoRemitente::quitar($record)) {
                                Notification::make()
                                    ->title('Ya no se puede quitar')
                                    ->body('Ya no tiene ese pago, ya se entregó o ya se cobró su domicilio contando ese pago. Si hace falta, usa «Ajustar cobro».')
                                    ->warning()
                                    ->send();

                                return;
                            }

                            Notification::make()
                                ->title('Pago del remitente quitado')
                                ->body('Va en la caja como un ajuste. El almacenaje lo paga el destinatario al retirar.')
                                ->success()
                                ->send();
                        }),

                    // «Devolver al remitente» (App\Services\DevolucionRemitente, 28 de noviembre): el comprador canceló y el
                    // paquete vuelve a quien lo envió. Administradores y caja, con el almacenaje sin cobro de entrada
                    static::accionDevolver(),

                    // «Enviar a otro lugar» (App\Services\EnvioAOtroLugar, 22 de diciembre): por flota, sin avisarle a nadie
                    static::accionEnviar(),

                    Tables\Actions\Action::make('ajustar_cobro')
                        ->label('Ajustar cobro')
                        ->icon('heroicon-o-scale')
                        ->color('gray')
                        ->visible(fn() => auth()->user()?->hasRole('admin'))
                        ->modalHeading('Ajustar cobro')
                        ->modalDescription('Registra una corrección de dinero. Queda en el libro de caja con tu nombre y el motivo; el cobro original no se modifica.')
                        ->modalSubmitActionLabel('Registrar ajuste')
                        ->form([
                            Forms\Components\TextInput::make('monto')
                                ->label('Monto del ajuste (Bs)')
                                ->numeric()
                                ->required()
                                ->rule('not_in:0')
                                ->helperText('Positivo: cobraste de más o de menos y entra dinero. Negativo: devolución o corrección que sale dinero.'),
                            Forms\Components\ToggleButtons::make('metodo')
                                ->label('Método')
                                ->options(self::METODOS_PAGO)
                                ->default('efectivo')
                                ->inline()
                                ->required(),
                            Forms\Components\TextInput::make('motivo')
                                ->label('Motivo')
                                ->required()
                                ->minLength(5)
                                ->maxLength(160),
                        ])
                        ->action(function (Package $record, array $data) {
                            Movimiento::create([
                                'tipo' => 'ajuste',
                                'package_id' => $record->id,
                                'codigo' => $record->codigo,
                                'lote' => $record->lote,
                                'monto' => round((float) $data['monto'], 2),
                                'metodo' => $data['metodo'],
                                'concepto' => 'Ajuste de cobro',
                                'nota' => trim($data['motivo']),
                            ]);

                            Notification::make()
                                ->title('Ajuste registrado en el libro de caja')
                                ->success()
                                ->send();
                        }),

                    // 15 días después del aviso de los 30 días al remitente, si nadie lo recogió (App\Services\PlazoCustodia).
                    // Solo el administrador, con un «¿Seguro?», y queda en la bitácora. Nada pasa solo
                    Tables\Actions\Action::make('dar_por_abandonado')
                        ->label('Dar por abandonado')
                        ->icon('heroicon-m-archive-box-x-mark')
                        ->color('danger')
                        ->visible(fn (Package $record): bool => Permisos::esAdmin() && PlazoCustodia::puedeAbandonarse($record))
                        ->authorize(fn (): bool => Permisos::esAdmin())
                        ->requiresConfirmation()
                        ->modalHeading(fn (Package $record): string => 'Dar por abandonado ' . $record->codigo)
                        ->modalDescription(fn (Package $record): string => 'Para ' . trim((string) $record->destinatario_nombre)
                            . ', de ' . trim((string) $record->remitente_nombre) . '. Lleva ' . $record->diasAlmacenaje() . ' días en la oficina. '
                            . (PlazoCustodia::avisado($record) ?? '') . ' y nadie lo recogió. '
                            . 'Deja de esperar, libera su casillero y queda en la bitácora. Si después alguien viene por él, se puede volver a «Pendiente» en «Editar».')
                        ->modalSubmitActionLabel('Dar por abandonado')
                        ->action(function (Package $record): void {
                            if (! PlazoCustodia::darPorAbandonado($record, auth()->user())) {
                                Notification::make()
                                    ->title('Ya no se puede dar por abandonado')
                                    ->body('Ya no espera en la oficina: se entregó, pasó a domicilio o alguien ya lo cambió.')
                                    ->warning()
                                    ->send();

                                return;
                            }

                            Notification::make()->title('Paquete dado por abandonado')->body($record->codigo . ' ya no espera en la oficina.')->success()->send();
                        }),

                    Tables\Actions\EditAction::make()
                        ->visible(fn() => auth()->user()?->hasRole('admin')),
                ])
                    ->label('Más acciones')
                    ->tooltip('Más acciones')
                    ->color('gray'),
            ])
            // Al tocar una fila se abre el detalle. Antes, al administrador lo llevaba directo a editar.
            ->recordUrl(null)
            ->searchPlaceholder('Código, nombre, celular…')
            ->emptyStateHeading($vacioTitulo)
            ->emptyStateDescription($vacioTexto)
            ->emptyStateIcon(VistaPaquetes::dato($vista, 'icono'))
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->defaultSort($en(VistaPaquetes::ENTREGADOS) ? 'fecha_entrega' : 'created_at', 'desc');

        // Las columnas de arriba son las de la computadora. En el celular se cambian por la tarjeta
        return $tarjetas
            ? $tabla->columns(static::tarjeta($vista))->contentGrid(['default' => 1])->recordClasses('eb-tarjeta')
            : $tabla;
    }

    /**
     * "Escribirle", en los paquetes que llevan 7 días sin recoger y a los que nadie les escribió todavía
     * (App\Services\PaquetesSinRecoger). Abre una ventana con el mensaje tal cual le va a llegar, el botón
     * "Escribirle por WhatsApp", que lo abre ya escrito, y "Ya le escribí", que lo anota. Van juntos a
     * propósito: WhatsApp se abre aparte, y al volver "Ya le escribí" sigue a la vista.
     */
    protected static function accionEscribirle(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('escribirle')
            ->label('Escribirle')
            ->icon('heroicon-m-chat-bubble-left-right')
            ->color('success')
            // En la tarjeta del celular va a todo el ancho, como "Entregar", pero en verde (css/app-movil.css)
            ->extraAttributes(['class' => 'eb-accion-escribir'])
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            // Con la ventana ya abierta sigue en pie aunque otra persona lo anote mientras tanto: así
            // "Ya le escribí" dice quién se adelantó, en vez de no hacer nada
            ->visible(fn (Package $record, $livewire): bool => PaquetesSinRecoger::falta($record)
                || (PaquetesSinRecoger::lleva($record)
                    && in_array('escribirle', (array) $livewire->mountedTableActions, true)
                    && (string) $livewire->mountedTableActionRecord === (string) $record->getKey()))
            // Sin ícono en la ventana: al lado del título le quitaba un cuarto del ancho al mensaje en el celular
            ->modalHeading('Escribirle por WhatsApp')
            ->modalDescription(fn (Package $record): string => 'Para ' . trim((string) $record->destinatario_nombre)
                . ', al ' . Telefono::corto($record->destinatario_telefono)
                . '. Lleva ' . $record->diasAlmacenaje() . ' días en la oficina.')
            ->modalContent(fn (Package $record) => view('filament.paquetes.escribirle', [
                'mensaje' => PaquetesSinRecoger::mensaje($record),
                'escrito' => PaquetesSinRecoger::escrito($record, conHora: true),
                'deBaja' => WhatsappBaja::estaDeBaja($record->destinatario_telefono),
                'sinWhatsapp' => PaquetesSinRecoger::enlace($record) === null,
            ]))
            // Con este ancho los tres botones entran en una fila en la computadora
            ->modalWidth(MaxWidth::ExtraLarge)
            ->modalSubmitActionLabel('Ya le escribí')
            ->modalSubmitAction(fn (StaticAction $action): StaticAction => $action->color('primary'))
            // Primero WhatsApp y después "Ya le escribí", en el orden en que se usan. Si alguien ya le
            // escribió, solo queda cerrar
            ->modalFooterActions(fn (Tables\Actions\Action $action, Package $record): array => $record->recordatorio_at !== null
                ? [$action->getModalCancelAction()->label('Cerrar')]
                : array_values(array_filter([
                    ($enlace = PaquetesSinRecoger::enlace($record)) !== null
                        ? $action->makeModalAction('whatsapp')
                            ->label('Escribirle por WhatsApp')
                            ->icon('heroicon-m-chat-bubble-left-right')
                            ->color('success')
                            ->url($enlace, shouldOpenInNewTab: true)
                        : null,
                    $action->getModalSubmitAction(),
                    $action->getModalCancelAction(),
                ])))
            ->action(function (Package $record): void {
                if (PaquetesSinRecoger::anotar($record, auth()->user())) {
                    Notification::make()
                        ->title('Anotado: le escribiste a ' . trim((string) $record->destinatario_nombre))
                        ->success()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('No hizo falta anotarlo')
                    ->body(PaquetesSinRecoger::escrito($record, conHora: true) ?? 'El paquete ya no espera en la oficina.')
                    ->warning()
                    ->send();
            });
    }

    /**
     * «Avisar a la vendedora», en una devolución que espera en la oficina (App\Services\DevolucionesVendedora). Como
     * «Escribirle»: la ventana trae el mensaje ya escrito, que se puede cambiar, «Escribirle por WhatsApp» lo abre en el
     * WhatsApp de la oficina con lo que diga el cuadro (gratis) y «Ya le avisé» lo anota. Ya avisada, sigue en los tres
     * puntos por si hay que escribirle otra vez.
     */
    protected static function accionAvisarVendedora(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('avisarVendedora')
            ->label('Avisar a la vendedora')
            ->icon('heroicon-m-arrow-uturn-left')
            ->color('success')
            ->extraAttributes(['class' => 'eb-accion-escribir'])
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            ->visible(fn (Package $record): bool => (bool) $record->devolucion_vendedora && $record->estado === 'pendiente')
            ->modalHeading('Avisar a la vendedora')
            ->modalDescription(fn (Package $record): string => 'Para ' . trim((string) $record->destinatario_nombre)
                . ', al ' . Telefono::corto($record->destinatario_telefono) . '. La devolución espera en ' . DevolucionesVendedora::LUGAR . '.')
            ->modalContent(fn (Package $record) => view('filament.paquetes.avisar-vendedora', [
                'mensaje' => DevolucionesVendedora::mensaje($record),
                'numero' => Telefono::paraWhatsapp($record->destinatario_telefono),
                'avisado' => DevolucionesVendedora::avisado($record),
                'largo' => DevolucionesVendedora::LARGO_MAXIMO,
            ]))
            ->modalWidth(MaxWidth::ExtraLarge)
            ->modalSubmitActionLabel('Ya le avisé')
            ->modalSubmitAction(fn (StaticAction $action): StaticAction => $action->color('primary'))
            ->action(function (Package $record): void {
                if (DevolucionesVendedora::anotarAviso($record, auth()->user())) {
                    Notification::make()->title('Anotado: le avisaste a ' . trim((string) $record->destinatario_nombre))->success()->send();

                    return;
                }

                Notification::make()
                    ->title('Ya estaba anotado')
                    ->body(DevolucionesVendedora::avisado($record) ?? 'La devolución ya no espera en la oficina.')
                    ->warning()
                    ->send();
            });
    }

    /**
     * "Ofrecer promoción", con una promoción encendida (App\Services\Promociones; lo eligió Franz el 30 de noviembre:
     * el sistema no le escribe solo al cliente). Como "Escribirle": la ventana muestra el mensaje tal cual le llega,
     * "Escribirle por WhatsApp" lo abre ya escrito en el WhatsApp de la oficina (gratis) y "Ya le escribí" lo anota,
     * también en los otros paquetes que el mismo destinatario tiene esperando, para no escribirle dos veces.
     */
    protected static function accionOfrecerPromocion(bool $tarjeta = false): Tables\Actions\Action
    {
        $accion = Tables\Actions\Action::make('ofrecer_promocion')
            ->label('Ofrecer promoción')
            ->icon('heroicon-m-megaphone')
            ->color('success')
            // En la tarjeta del celular va a todo el ancho y en verde, como "Escribirle" (css/app-movil.css)
            ->extraAttributes(['class' => 'eb-accion-escribir'])
            ->tooltip(fn (): ?string => ($p = Promociones::activa()) !== null ? 'Ofrecer «' . $p->nombre . '» (' . Promociones::descuento($p) . ')' : null)
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            // Con la ventana ya abierta sigue en pie aunque otra persona lo anote mientras tanto: así "Ya le escribí"
            // dice quién se adelantó, en vez de no hacer nada
            ->visible(fn (Package $record, $livewire): bool => Promociones::falta($record)
                || (Promociones::activa() !== null
                    && Promociones::esperaEnOficina($record)
                    && in_array('ofrecer_promocion', (array) $livewire->mountedTableActions, true)
                    && (string) $livewire->mountedTableActionRecord === (string) $record->getKey()))
            ->modalHeading(fn (): string => 'Ofrecer «' . (Promociones::activa()?->nombre ?? 'la promoción') . '»')
            ->modalDescription(function (Package $record): string {
                $otros = Promociones::otrosEnOficina($record);

                return 'Para ' . trim((string) $record->destinatario_nombre) . ', al ' . Telefono::corto($record->destinatario_telefono) . '.'
                    . ($otros !== [] ? ' También tiene en la oficina: ' . implode(', ', $otros) . '.' : '');
            })
            ->modalContent(function (Package $record) {
                $promocion = Promociones::activa();

                return view('filament.paquetes.escribirle', [
                    'mensaje' => $promocion !== null ? Promociones::mensaje($promocion, $record) : '',
                    'escrito' => $promocion !== null ? Promociones::ofrecida($record, $promocion, conHora: true) : 'La promoción ya se apagó',
                    'deBaja' => WhatsappBaja::estaDeBaja($record->destinatario_telefono),
                    'sinWhatsapp' => Telefono::paraWhatsapp($record->destinatario_telefono) === null,
                ]);
            })
            ->modalWidth(MaxWidth::ExtraLarge)
            ->modalSubmitActionLabel('Ya le escribí')
            ->modalSubmitAction(fn (StaticAction $action): StaticAction => $action->color('primary'))
            // Primero WhatsApp y después "Ya le escribí", en el orden en que se usan. Si ya se le ofreció (o se apagó
            // la promoción), solo queda cerrar
            ->modalFooterActions(function (Tables\Actions\Action $action, Package $record): array {
                $promocion = Promociones::activa();

                if ($promocion === null || ! Promociones::falta($record, $promocion)) {
                    return [$action->getModalCancelAction()->label('Cerrar')];
                }

                return array_values(array_filter([
                    ($enlace = Promociones::enlace($promocion, $record)) !== null
                        ? $action->makeModalAction('whatsapp')
                            ->label('Escribirle por WhatsApp')
                            ->icon('heroicon-m-chat-bubble-left-right')
                            ->color('success')
                            ->url($enlace, shouldOpenInNewTab: true)
                        : null,
                    $action->getModalSubmitAction(),
                    $action->getModalCancelAction(),
                ]));
            })
            ->action(function (Package $record): void {
                abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);
                $promocion = Promociones::activa();

                if ($promocion !== null && Promociones::anotar($record, $promocion, auth()->user())) {
                    Notification::make()
                        ->title('Anotado: le ofreciste «' . $promocion->nombre . '» a ' . trim((string) $record->destinatario_nombre))
                        ->success()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('No hizo falta anotarlo')
                    ->body($promocion === null
                        ? 'La promoción ya se apagó.'
                        : (Promociones::ofrecida($record, $promocion, conHora: true) ?? 'El paquete ya no espera en la oficina.'))
                    ->warning()
                    ->send();
            });

        // En la tabla de la computadora, solo el megáfono (el nombre de la promoción, al pasar el mouse): con el texto
        // en cada fila, la tabla no entraba en una pantalla de 1366 px y «Entregar» quedaba afuera. En la tarjeta del
        // celular, el botón a todo el ancho con su texto
        return $tarjeta ? $accion : $accion->iconButton();
    }

    /**
     * Debajo del nombre del destinatario: su celular y, mientras el paquete espera en la oficina, si ya se
     * le escribió a los 7 días ("Le escribió Ana el 18 de noviembre").
     */
    protected static function celularYRecordatorio(Package $paquete): string|HtmlString
    {
        $celular = Telefono::corto($paquete->destinatario_telefono);
        $lineas = static::seguimiento($paquete);

        return $lineas !== [] ? new HtmlString(collect([$celular, ...$lineas])->map(fn (string $l): string => e($l))->implode('<br>')) : $celular;
    }

    /**
     * Lo que se hizo con un paquete que espera: si ya se le escribió a los 7 días (PaquetesSinRecoger), si ya se le avisó
     * al remitente a los 30 (PlazoCustodia) y desde cuándo se puede dar por abandonado. Debajo del celular, en la tabla
     * y en la tarjeta.
     *
     * @return list<string>
     */
    protected static function seguimiento(Package $paquete): array
    {
        if ($paquete->estado !== 'pendiente') {
            return [];
        }

        $promocion = Promociones::activa();
        // Lo que pidió su vendedora desde su página (App\Services\SolicitudesPaquete)
        $pide = SolicitudesPaquete::enLaFila($paquete);

        // Una devolución a la vendedora lo dice siempre, con si ya se le avisó
        if ($paquete->devolucion_vendedora) {
            return array_values(array_filter([
                'Devolución a la vendedora (' . DevolucionesVendedora::LUGAR . ')',
                DevolucionesVendedora::avisado($paquete) ?? 'Falta avisarle a la vendedora',
            ]));
        }

        return array_values(array_filter([
            ...$pide,
            PaquetesSinRecoger::escrito($paquete),
            PlazoCustodia::avisado($paquete),
            PlazoCustodia::textoAbandono($paquete),
            // Con una promoción encendida: «Le ofreció Ana «Sin micros» el 30 de noviembre»
            $promocion !== null ? Promociones::ofrecida($paquete, $promocion) : null,
        ]));
    }

    /**
     * Un paquete en el celular: una tarjeta en vez de una fila de una tabla de un metro de ancho.
     *
     * Es una sola columna con su propia vista (resources/views/filament/tables/tarjeta-paquete.blade.php);
     * el estilo está en public/css/app-movil.css. La búsqueda mira los mismos datos que en la tabla:
     * la dirección, solo en las secciones que la muestran.
     */
    protected static function tarjeta(string $vista): array
    {
        $buscar = [
            'codigo', 'lote', 'destinatario_nombre', 'destinatario_telefono',
            'descripcion', 'remitente_nombre', 'remitente_telefono', 'ubicacion',
        ];

        if (in_array($vista, [VistaPaquetes::DOMICILIO, VistaPaquetes::EN_RUTA], true)) {
            $buscar[] = 'domicilio_direccion';
        }

        return [
            Stack::make([
                Tables\Columns\ViewColumn::make('tarjeta')
                    ->view('filament.tables.tarjeta-paquete')
                    ->state(fn (Package $record): array => static::datosDeTarjeta($record, $vista))
                    ->searchable($buscar),
            ]),
        ];
    }

    /**
     * Lo que muestra la tarjeta de un paquete, ya en texto: la vista solo lo acomoda.
     *
     * La insignia de arriba dice lo que distingue a un paquete de otro en esa sección: en "Retiro en
     * oficina", los días que lleva guardado; en "Entregados", dónde se entregó; en las demás, su estado.
     * Los datos son los que en la tabla van en las columnas propias de cada sección.
     *
     * @return array{codigo: string, insignia: array{0: string, 1: string|array<int, string>, 2: ?string}, nombre: string, celular: string, casillero: ?string, datos: array<int, array{0: string, 1: string}>, direccion: ?string, paquete: string, avisos: array<int, string>, escrito: ?string}
     */
    protected static function datosDeTarjeta(Package $paquete, string $vista): array
    {
        $enRuta = $paquete->domicilio && $paquete->domicilio_estado === 'en_ruta';
        $domicilio = $paquete->domicilio_monto !== null
            ? ['Domicilio', CobroDomicilio::bs((float) $paquete->domicilio_monto)]
            : null;
        $entrega = ($dia = VistaPaquetes::entrega($paquete)) ? ['Entrega', $dia] : null;

        $insignia = VistaPaquetes::estado($paquete);

        switch ($vista) {
            case VistaPaquetes::OFICINA:
                $dias = $paquete->diasAlmacenaje();
                $plazo = (int) config('encarbox.sitio.plazo_custodia_dias', 30);
                $insignia = [
                    $dias === 1 ? '1 día' : $dias . ' días',
                    $dias > $plazo ? 'danger' : ($dias > 7 ? 'warning' : 'gray'),
                    null,
                ];
                $devolver = DevolucionDomicilio::pendiente($paquete);
                $datos = [
                    ['A cobrar hoy', CobroDomicilio::bs(max(0.0, round($paquete->almacenajeTotal() - (float) $paquete->almacenaje_pagado, 2)))],
                    // Como en la tabla: lo pagó el remitente al dejarlo, o pagó la entrega a domicilio y lo recoge aquí
                    PagoRemitente::pagado($paquete) ? ['Almacenaje', 'Lo pagó el remitente'] : null,
                    $devolver !== null ? ['Devolverle', CobroDomicilio::bs($devolver)] : null,
                ];
                break;

            case VistaPaquetes::DOMICILIO:
                $datos = [$domicilio, $entrega];
                break;

            case VistaPaquetes::EN_RUTA:
                $datos = [
                    ['Lleva', $paquete->repartidor?->name ?? $paquete->domicilio_repartidor ?? 'Sin asignar'],
                    $domicilio,
                ];
                break;

            case VistaPaquetes::ENTREGADOS:
                $devuelto = $paquete->estado === 'devuelto';
                $enviado = EnvioAOtroLugar::enviado($paquete);
                $insignia = match (true) {
                    $devuelto || $enviado => VistaPaquetes::estado($paquete),
                    (bool) $paquete->domicilio => ['A domicilio', 'success', 'heroicon-m-home'],
                    default => ['En oficina', 'success', 'heroicon-m-building-storefront'],
                };
                $datos = [
                    $paquete->fecha_entrega
                        ? [$devuelto ? 'Devuelto' : ($enviado ? 'Enviado' : 'Entregado'), static::fechaDeTarjeta($paquete->fecha_entrega) . ', ' . $paquete->fecha_entrega->format('H:i')]
                        : null,
                    $paquete->entregadoPor ? [$devuelto ? 'Devolvió' : ($enviado ? 'Envió' : 'Entregó'), $paquete->entregadoPor->name] : null,
                    $enviado ? ($paquete->enviado_con || $paquete->enviado_guia ? ['Con', trim($paquete->enviado_con . ' ' . ($paquete->enviado_guia ? '(guía ' . $paquete->enviado_guia . ')' : ''))] : null)
                        : (filled($paquete->retirado_por) ? ['Recibió', $paquete->retirado_por] : null),
                ];
                break;

            default:
                $datos = [$entrega, ['Registrado', static::fechaDeTarjeta($paquete->created_at)]];
        }

        return [
            'codigo' => (string) $paquete->codigo,
            'insignia' => $insignia,
            'nombre' => (string) $paquete->destinatario_nombre,
            'celular' => Telefono::corto($paquete->destinatario_telefono),
            // El casillero sirve mientras el paquete está guardado; en ruta, entregado o abandonado ya no está ahí
            // Lo que viaja a otra sucursal tampoco está en el suyo todavía
            'casillero' => $paquete->estado === 'pendiente' && ! $enRuta && filled($paquete->ubicacion)
                ? (string) $paquete->ubicacion
                : null,
            'datos' => array_values(array_filter($datos)),
            'direccion' => in_array($vista, [VistaPaquetes::DOMICILIO, VistaPaquetes::EN_RUTA], true)
                ? (filled($paquete->domicilio_direccion) ? (string) $paquete->domicilio_direccion : 'Sin dirección')
                : null,
            'paquete' => collect([$paquete->descripcion, static::remitente($paquete)])->filter()->implode(' · '),
            'avisos' => static::avisos($paquete),
            // Como en la tabla, debajo del celular: si ya se le escribió a los 7 días sin recoger, si ya se le avisó al
            // remitente a los 30 y desde cuándo se puede dar por abandonado
            'escrito' => implode(' · ', static::seguimiento($paquete)) ?: null,
        ];
    }

    /** "11 de noviembre", y con el año cuando no es el de hoy: en la tarjeta no hay columna que lo diga. */
    protected static function fechaDeTarjeta(\Carbon\CarbonInterface $fecha): string
    {
        return Domicilio::fechaLegible($fecha) . ($fecha->isCurrentYear() ? '' : ' de ' . $fecha->year);
    }

    /** La segunda línea de la columna "Paquete": quién lo dejó y lo que conviene saber al buscarlo. */
    protected static function resumen(Package $paquete): string
    {
        return collect([static::remitente($paquete), ...static::avisos($paquete)])->implode(' · ');
    }

    /** "De Tienda Sol": quién dejó el paquete, recortado para que no ocupe toda la línea. */
    protected static function remitente(Package $paquete): string
    {
        return 'De ' . Str::limit((string) $paquete->remitente_nombre, 24);
    }

    /**
     * Lo que hay que tener presente al ir a buscar el paquete: si son varios bultos y si es frágil.
     *
     * @return array<int, string>
     */
    protected static function avisos(Package $paquete): array
    {
        return array_values(array_filter([
            $paquete->bultos > 1 ? $paquete->bultos . ' bultos' : null,
            $paquete->fragil ? 'Frágil' : null,
        ]));
    }

    /** Lo que ve el personal antes de enviar el comprobante: a quién va, qué lleva y si ya se envió. */
    /** ¿Este sistema imprime al registrar? (En una laptop de pruebas se apaga con IMPRIMIR_AL_REGISTRAR=false.) */
    public static function seImprimeAlRegistrar(): bool
    {
        return (bool) config('encarbox.imprimir_al_registrar');
    }

    /** ¿Se puede mandar el comprobante por WhatsApp? Hace falta la API encendida y la plantilla habilitada. */
    public static function comprobantePorWhatsappDisponible(): bool
    {
        return config('encarbox.whatsapp_api_enabled') && config('encarbox.whatsapp_comprobante_remitente');
    }

    protected static function resumenComprobante(Package $paquete): string
    {
        $paquetes = ComprobanteRemitente::paquetes($paquete);

        $texto = 'Se enviará por WhatsApp a ' . $paquete->remitente_nombre
            . ' (' . Telefono::corto($paquete->remitente_telefono) . ') el recibo '
            . ComprobanteRemitente::numero($paquete) . ', con ' . ComprobanteRemitente::cantidad($paquetes->count()) . '.';

        $ultimo = ComprobanteRemitente::ultimoEnvio($paquetes);

        return $ultimo
            ? $texto . ' Ya se le envió el ' . Domicilio::fechaLegible($ultimo->created_at) . ' a las ' . $ultimo->created_at->format('H:i') . '.'
            : $texto;
    }

    /** Paquetes y registrar: administradores y caja (App\Support\Permisos). El repartidor ve lo suyo en Mi ruta. */
    public static function canViewAny(): bool
    {
        return Permisos::puede(Permisos::REGISTRAR);
    }

    public static function canCreate(): bool
    {
        return Permisos::puede(Permisos::REGISTRAR);
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return auth()->user()?->hasRole('admin') ?? false;
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            // La lista completa y sus secciones (los submenús de "Paquetes")
            'index' => Pages\ListPackages::route(VistaPaquetes::dato(VistaPaquetes::TODOS, 'ruta')),
            VistaPaquetes::OFICINA => Pages\PaquetesEnOficina::route(VistaPaquetes::dato(VistaPaquetes::OFICINA, 'ruta')),
            VistaPaquetes::DOMICILIO => Pages\PaquetesADomicilio::route(VistaPaquetes::dato(VistaPaquetes::DOMICILIO, 'ruta')),
            VistaPaquetes::EN_RUTA => Pages\PaquetesEnRuta::route(VistaPaquetes::dato(VistaPaquetes::EN_RUTA, 'ruta')),
            VistaPaquetes::ENTREGADOS => Pages\PaquetesEntregados::route(VistaPaquetes::dato(VistaPaquetes::ENTREGADOS, 'ruta')),
            'create' => Pages\CreatePackage::route('/create'),
            'edit' => Pages\EditPackage::route('/{record}/edit'),
        ];
    }

    /**
     * "Paquetes" en el menú lleva a la lista completa. Debajo se abren sus secciones
     * (Retiro en oficina, A domicilio, En ruta y Entregados), cada una con su propia dirección.
     */
    public static function getNavigationItems(): array
    {
        $base = static::getRouteBaseName();
        $secciones = array_diff(array_keys(VistaPaquetes::VISTAS), [VistaPaquetes::TODOS]);

        // Los números del menú salen de una sola consulta, y solo si el menú se llega a dibujar
        $cantidades = null;
        $cantidad = function (string $vista) use (&$cantidades): ?string {
            $cantidades ??= VistaPaquetes::cantidades();

            return ($cantidades[$vista] ?? 0) > 0 ? (string) $cantidades[$vista] : null;
        };

        $items = [
            NavigationItem::make(static::getNavigationLabel())
                ->group(static::getNavigationGroup())
                ->icon(static::getNavigationIcon())
                ->activeIcon(static::getActiveNavigationIcon())
                // En una sección se marca la sección, no "Paquetes"
                ->isActiveWhen(fn (): bool => request()->routeIs("{$base}.*")
                    && ! request()->routeIs(...array_map(fn (string $vista): string => "{$base}.{$vista}", $secciones)))
                ->badge(static::getNavigationBadge(), color: static::getNavigationBadgeColor())
                ->badgeTooltip(static::getNavigationBadgeTooltip())
                ->sort(static::getNavigationSort())
                ->url(static::getNavigationUrl()),
        ];

        foreach (array_values($secciones) as $orden => $vista) {
            $item = NavigationItem::make(VistaPaquetes::dato($vista, 'etiqueta'))
                ->group(static::getNavigationGroup())
                ->parentItem(static::getNavigationLabel())
                ->icon(VistaPaquetes::dato($vista, 'icono'))
                ->isActiveWhen(fn (): bool => request()->routeIs("{$base}.{$vista}"))
                ->badge(fn (): ?string => $cantidad($vista), color: 'gray')
                ->sort($orden)
                ->url(static::getUrl($vista));

            if ($vista === VistaPaquetes::OFICINA) {
                static::avisoSinRecoger($item, fn (): ?string => $cantidad($vista));
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * Mientras falte escribirle a alguien que lleva 7 días sin recoger (App\Services\PaquetesSinRecoger), el
     * número de "Retiro en oficina" se pone rojo y cuenta esos, como el del Mapa de domicilios con los cobros
     * sin pagar. Cuando no falta ninguno, vuelve a ser el gris de siempre ($deSiempre): cuántos esperan en la
     * oficina. Como los demás números, se cuenta solo si el menú se llega a dibujar, y una sola vez.
     */
    protected static function avisoSinRecoger(NavigationItem $item, \Closure $deSiempre): void
    {
        $porEscribir = null;
        $cuantos = function () use (&$porEscribir): int {
            return $porEscribir ??= PaquetesSinRecoger::cuantos();
        };

        $item
            ->badge(
                fn (): ?string => $cuantos() > 0 ? (string) $cuantos() : $deSiempre(),
                color: fn (): string => $cuantos() > 0 ? 'danger' : 'gray',
            )
            ->badgeTooltip(fn (): ?string => match ($cuantos()) {
                0 => null,
                1 => '1 paquete lleva ' . PaquetesSinRecoger::DIAS . ' días o más sin recoger: escríbele por WhatsApp',
                default => $cuantos() . ' paquetes llevan ' . PaquetesSinRecoger::DIAS . ' días o más sin recoger: escríbeles por WhatsApp',
            });
    }

    public static function getNavigationBadge(): ?string
    {
        $vencidos = static::getModel()::query()
            ->where('estado', 'pendiente')
            ->almacenajeDesdeAntesDe(PlazoCustodia::limite())
            ->count();

        return $vencidos > 0 ? (string) $vencidos : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Paquetes con ' . PlazoCustodia::dias() . ' días o más sin retirar';
    }
}