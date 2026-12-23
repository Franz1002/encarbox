<?php

namespace App\Filament\Resources\PackageResource\Pages;

use App\Filament\Resources\PackageResource;
use App\Models\Captura;
use App\Models\Package;
use App\Models\Vendedor;
use App\Services\AvisoDestinatario;
use App\Services\Avisos\AvisosVendedor;
use App\Services\CapturaEtiquetas;
use App\Services\Casilleros;
use App\Services\CobroDomicilio;
use App\Services\ComprobanteRemitente;
use App\Services\LecturaEtiquetas;
use App\Services\PagoRemitente;
use App\Services\PantallaMostrador;
use App\Services\PedidosVendedor;
use App\Services\TicketTermico;
use App\Support\Exito;
use App\Support\CasillerosDelRegistro;
use App\Support\OpcionesRegistro;
use App\Services\DevolucionesVendedora;
use App\Services\RecojosGrandes;
use App\Services\EnvioAOtroLugar;
use App\Services\Sucursales;
use App\Services\Traslados;
use App\Models\RecojoGrande;
use App\Filament\Pages\RecojoGrande as PaginaRecojoGrande;
use App\Support\Permisos;
use App\Support\Telefono;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Components\Actions\Action as FormAction;
use Filament\Forms\Components\Repeater;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use App\Jobs\EnviarAvisoWhatsapp;
use App\Jobs\EnviarComprobanteRemitente;

class CreatePackage extends CreateRecord
{
    protected static string $resource = PackageResource::class;

    /**
     * Lo que se eligió en "Comprobante del remitente". Una casilla que no estaba a la vista queda
     * como siempre fue: el ticket se imprime y el WhatsApp no sale.
     */
    private bool $imprimirComprobante = true;

    /** Este recibo es una devolución a la vendedora (App\Services\DevolucionesVendedora): sin costo ni plantillas. */
    private bool $esDevolucion = false;

    private bool $comprobantePorWhatsapp = false;

    /**
     * Una tanda de un recojo grande (App\Services\RecojosGrandes): el remitente es el del recojo, los paquetes van a su
     * recibo y solo salen los talones; el comprobante, al terminar el recojo. Bloqueada: la pone el servidor al abrir.
     */
    #[Locked]
    public ?int $recojoId = null;

    /** Los paquetes que guardó este registro (en un recojo grande, solo los de la tanda; si no, los del recibo). */
    private array $idsRegistrados = [];

    /**
     * ¿El casillero de este registro es automático (la lista "Automático: B4") o escrito a mano? Se decide al abrir la
     * página y queda así hasta guardar: si alguien lo cambia en Ajustes con un registro abierto, el campo no se
     * transforma a medio llenar (vale desde el próximo).
     */
    public bool $casilleroAutomatico = false;

    /**
     * "Está lleno", tocado en este registro: [casillero => clave del paquete desde el que vale]. Los paquetes de antes
     * del recibo se quedan donde iban; en el mueble se marca al guardar, con lo que quedó adentro.
     *
     * @var array<string, string>
     */
    public array $llenosDesde = [];

    /**
     * Registrar con la cámara del celular (App\Services\CapturaEtiquetas): la conexión de este registro, que va en el QR.
     * Bloqueada: el navegador no la puede cambiar; solo el servidor.
     */
    #[Locked]
    public ?string $capturaToken = null;

    /** ¿Se tocó «Registrar y empezar otro recibo»? Entonces el celular sigue conectado al registro que empieza. */
    private bool $otroRecibo = false;

    /** Las fotos del celular que se registraron en este recibo: [id de la foto => id del paquete]. */
    private array $capturasUsadas = [];

    public function mount(): void
    {
        $this->casilleroAutomatico = $this->enSuOficina(fn (): bool => Casilleros::activos());

        parent::mount();

        $this->empezarTanda();
        $this->retomarCaptura();
    }

    /**
     * Con el mueble de la oficina donde se registra. El general en «Todas» la elige en el formulario
     * (CasillerosDelRegistro::origen): sin esto no habría ninguna, y el casillero se escribiría a mano.
     */
    private function enSuOficina(callable $hacer): mixed
    {
        return Sucursales::conOficina(CasillerosDelRegistro::origen($this), $hacer);
    }

    public function getTitle(): string
    {
        $recojo = $this->recojo();

        return $recojo !== null ? 'Tanda · ' . $recojo->remitente_nombre : parent::getTitle();
    }

    /** El recojo grande de esta tanda, si es una (y sigue abierto). */
    public function recojo(): ?RecojoGrande
    {
        return $this->recojoId ? RecojoGrande::find($this->recojoId) : null;
    }

    /**
     * Desde «Recojo grande»: ?recojo=7&tanda=5 abre el registro con el remitente del recojo y 5 paquetes en blanco (la
     * tarifa, la del primero, como al agregar uno). Un recojo terminado o que no existe abre un registro normal.
     */
    private function empezarTanda(): void
    {
        $id = (int) request()->query('recojo', 0);
        $recojo = $id > 0 ? RecojoGrande::find($id) : null;

        if ($recojo === null || ! $recojo->abierto()) {
            return;
        }

        $this->recojoId = $recojo->id;
        $tanda = (int) request()->query('tanda', 1);
        $tanda = in_array($tanda, RecojosGrandes::TANDAS, true) ? $tanda : 1;

        $this->data['remitente_nombre'] = $recojo->remitente_nombre;
        $this->data['remitente_telefono'] = Telefono::corto($recojo->remitente_telefono);
        $this->data['es_devolucion'] = false;

        $items = array_filter((array) ($this->data['paquetes'] ?? []), 'is_array');
        $modelo = reset($items) ?: [];

        for ($i = count($items); $i < $tanda; $i++) {
            $items[(string) Str::uuid()] = $modelo;
        }

        $this->data['paquetes'] = $items;
    }

    public function create(bool $another = false): void
    {
        $this->otroRecibo = $another;

        parent::create($another);
    }

    /**
     * Crea un registro por cada paquete de la lista. Todos comparten el mismo
     * número de recibo (lote) y cada uno tiene su propio código.
     * Al registrar no se cobra nada: el almacenaje lo paga el destinatario al retirar. Salvo que el remitente pague el
     * de algún paquete al dejarlo (App\Services\PagoRemitente): ese entra a la caja junto con el registro.
     */
    protected function handleRecordCreation(array $data): Model
    {
        $this->imprimirComprobante = (bool) ($data['imprimir_comprobante'] ?? true);
        $this->comprobantePorWhatsapp = (bool) ($data['comprobante_whatsapp'] ?? false);

        // Una tanda de un recojo grande: el remitente es el del recojo (lo que mande la página no cuenta) y el
        // comprobante sale al terminar el recojo, con todos sus paquetes
        if ($this->recojoId !== null) {
            $recojo = $this->recojo();

            if ($recojo === null || ! $recojo->abierto()) {
                throw ValidationException::withMessages(['data.remitente_nombre' => 'Ese recojo ya se terminó. Vuelve a «Recojo grande».']);
            }

            $data['remitente_nombre'] = $recojo->remitente_nombre;
            $data['remitente_telefono'] = $recojo->remitente_telefono;
            $data['es_devolucion'] = false;
            $data['imprimir_comprobante'] = false;
            $data['comprobante_whatsapp'] = false;
            $this->imprimirComprobante = false;
            $this->comprobantePorWhatsapp = false;
        }

        // Se recuerda para el próximo registro de esta persona (solo las casillas que vio; no en una tanda)
        if ($this->recojoId === null) {
            OpcionesRegistro::recordar(auth()->user(), array_filter([
                'imprimir' => $data['imprimir_comprobante'] ?? null,
                'whatsapp' => $data['comprobante_whatsapp'] ?? null,
            ], fn ($valor): bool => $valor !== null));
        }

        // Una devolución a la vendedora: sin costo, sin pago del remitente, al lugar DEVOLUCIONES (fuera del mueble y del
        // reparto) y con el comprobante impreso, que se lleva quien la deja. Nada por WhatsApp: a la vendedora se le avisa
        // a mano desde Paquetes («Avisar a la vendedora»)
        $this->esDevolucion = (bool) ($data['es_devolucion'] ?? false);
        unset($data['es_devolucion']);

        if ($this->esDevolucion) {
            $this->imprimirComprobante = true;
            $this->comprobantePorWhatsapp = false;

            foreach (array_keys($data['paquetes']) as $clave) {
                $data['paquetes'][$clave]['costo_almacenaje'] = 0;
                $data['paquetes'][$clave]['pago_remitente'] = false;
                $data['paquetes'][$clave]['ubicacion'] = DevolucionesVendedora::LUGAR;
            }

            return $this->crearRecibo($data, array_fill(0, count($data['paquetes']), DevolucionesVendedora::LUGAR));
        }

        // Con el casillero automático (App\Services\Casilleros), el reparto final se hace en fila, con cómo está el mueble
        // en ese momento: si dos personas registran a la vez, nadie se lleva el mismo último lugar. Un paquete en
        // "Automático" nunca se guarda como "AUTO", aunque la página haya llegado armada a mano
        $hayAutomatico = collect($data['paquetes'])->contains(fn (array $p): bool => ($p['ubicacion'] ?? null) === Casilleros::AUTOMATICO);

        $armados = $this->enSuOficina(fn (): bool => Casilleros::armados());

        if ($armados && ($this->casilleroAutomatico || $hayAutomatico)) {
            $this->repartido = true;
            // Lo que mostraba la pantalla vale para el aviso solo si en este pedido no cambió ningún dato del reparto
            // (un campo que se envía junto con "Crear" cambia el casillero sin que la pantalla lo haya mostrado)
            $mismaPantalla = $this->claveVista !== null && $this->claveVista === CasillerosDelRegistro::clave($this);
            $paquetes = (array) ($this->data['paquetes'] ?? []);

            // En fila con el mueble de cada oficina del recibo: lo que viaja reserva su casillero allá (App\Services\Traslados)
            return Casilleros::enFilaDe(CasillerosDelRegistro::oficinas($this), fn (): Model => $this->enSuOficina(function () use ($data, $mismaPantalla, $paquetes): Model {
                $casilleros = CasillerosDelRegistro::asignar($this);

                if ($mismaPantalla) {
                    foreach (array_values(array_keys($paquetes)) as $i => $uuid) {
                        $antes = $this->casillerosVistos[$uuid] ?? null;

                        if ($antes !== null && $antes !== ($casilleros[$i] ?? null)) {
                            $this->cambiosDeCasillero[] = [(string) strtok((string) ($paquetes[$uuid]['destinatario_nombre'] ?? ''), ' '), $antes, $casilleros[$i]];
                        }
                    }
                }

                $recibo = $this->crearRecibo($data, $casilleros);

                // "Está lleno" de este registro: ahora sí en el mueble, con lo que quedó adentro (también lo de este
                // recibo), así se quita sola cuando sale uno. Si falla, el registro ya está guardado y sigue
                if (Permisos::puede(Permisos::CASILLEROS)) {
                    foreach (array_keys(CasillerosDelRegistro::llenos($this)) as $codigo) {
                        try {
                            Casilleros::marcar($codigo);
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }
                }

                return $recibo;
            }));
        }

        // Con el mueble armado pero el automático apagado, lo escrito se guarda bien escrito ("b-12" → B12): si no,
        // no contaría en su casillero
        $casilleros = $armados
            ? array_map(fn (array $p): ?string => Casilleros::normalizar($p['ubicacion'] ?? null), $data['paquetes'])
            : [];

        return $this->crearRecibo($data, $casilleros);
    }

    /**
     * Crea los paquetes del recibo, en una transacción: todos con el mismo número de recibo (el del primero) y cada uno
     * con su casillero, si viene en $casilleros (en el orden del formulario).
     *
     * @param  array<int, ?string>  $casilleros
     */
    private function crearRecibo(array $data, array $casilleros): Model
    {
        $this->capturasUsadas = [];
        $this->idsRegistrados = [];

        return DB::transaction(function () use ($data, $casilleros) {
            // En un recojo grande, todas las tandas van al mismo recibo. La fila del recojo queda bloqueada hasta el
            // final: si dos personas guardan tandas a la vez, la segunda espera y usa el recibo de la primera
            $reciboRecojo = null;

            if ($this->recojoId !== null) {
                try {
                    $reciboRecojo = RecojosGrandes::reciboParaTanda($this->recojoId);
                } catch (\InvalidArgumentException $e) {
                    throw ValidationException::withMessages(['data.remitente_nombre' => $e->getMessage()]);
                }
            }

            $comunes = [
                'remitente_nombre' => $data['remitente_nombre'],
                'remitente_telefono' => $data['remitente_telefono'],
                'registrado_por' => auth()->id(),
                // La que eligió el general mirando «Todas»; si no, la de quien registra (Sucursales::paraRegistrar)
                'sucursal_id' => $origen = filled($data['sucursal_id'] ?? null) ? (int) $data['sucursal_id'] : Sucursales::paraRegistrar(),
            ];

            $primero = null;
            $metodoPago = $data['pago_remitente_metodo'] ?? null;

            // Las claves de cada paquete en la pantalla (lo guardado viene en orden, sin ellas): un error va en su paquete
            $claves = array_keys(array_filter((array) ($this->data['paquetes'] ?? []), 'is_array'));

            foreach (array_values($data['paquetes']) as $orden => $datosPaquete) {
                if (($casilleros[$orden] ?? null) !== null) {
                    $datosPaquete['ubicacion'] = $casilleros[$orden];
                }

                // No es una columna: el pedido que el vendedor anotó en su página, si se trajo de ahí
                $pedido = (int) ($datosPaquete['pedido_id'] ?? 0);
                unset($datosPaquete['pedido_id']);

                // Tampoco: la foto del celular de la que salió, si se capturó con la cámara
                $captura = (int) ($datosPaquete['captura_id'] ?? 0);
                unset($datosPaquete['captura_id'], $datosPaquete['captura_dudas'], $datosPaquete['captura_motivo'], $datosPaquete['captura_de'], $datosPaquete['captura_mano']);

                // No es una columna: dice si el remitente paga el almacenaje de este paquete ahora
                $pagaRemitente = (bool) ($datosPaquete['pago_remitente'] ?? false);
                unset($datosPaquete['pago_remitente']);

                if ($pagaRemitente && empty($datosPaquete['se_envia']) && ! is_string($metodoPago)) {
                    throw ValidationException::withMessages(['data.pago_remitente_metodo' => 'Elige cómo pagó el remitente.']);
                }

                // Tampoco: «Se envía a otro lugar» y sus datos (App\Services\EnvioAOtroLugar). Sin costo, casillero ni pago
                $envio = ! $this->esDevolucion && ! empty($datosPaquete['se_envia']) ? [
                    'a' => $datosPaquete['enviado_a'] ?? null,
                    'con' => $datosPaquete['enviado_con'] ?? null,
                    'guia' => $datosPaquete['enviado_guia'] ?? null,
                    'el' => $datosPaquete['enviado_el'] ?? null,
                ] : null;
                unset($datosPaquete['se_envia'], $datosPaquete['enviado_a'], $datosPaquete['enviado_con'], $datosPaquete['enviado_guia'], $datosPaquete['enviado_el']);

                if ($envio !== null) {
                    $pagaRemitente = false;
                    unset($datosPaquete['destino_id'], $datosPaquete['ubicacion']);
                    $datosPaquete['costo_almacenaje'] = 0;
                }

                // Tampoco: «¿Dónde lo recoge?». Si es en otra sucursal, ya es de allá y queda en camino (App\Services\Traslados)
                $destino = $this->esDevolucion ? null : Traslados::destino($datosPaquete['destino_id'] ?? null, $origen);
                unset($datosPaquete['destino_id']);

                $paquete = Package::create(array_merge(
                    $comunes,
                    $datosPaquete,
                    ['lote' => $primero?->lote ?? $reciboRecojo],
                    $destino !== null ? ['sucursal_id' => $destino, 'sucursal_origen_id' => $origen, 'estado' => Package::EN_CAMINO] : [],
                ));
                $this->idsRegistrados[] = $paquete->getKey();

                if ($this->esDevolucion) {
                    $paquete->forceFill(['devolucion_vendedora' => true])->save();
                }

                if ($envio !== null) {
                    try {
                        EnvioAOtroLugar::alRegistrar($paquete, auth()->user(), $envio);
                    } catch (\InvalidArgumentException $e) {
                        throw ValidationException::withMessages(['data.paquetes.' . ($claves[$orden] ?? $orden) . '.enviado_a' => $e->getMessage()]);
                    }
                }

                if (!$primero) {
                    if ($reciboRecojo === null) {
                        $paquete->update([
                            'lote' => 'R-' . str_pad((string) $paquete->id, 5, '0', STR_PAD_LEFT),
                        ]);

                        if ($this->recojoId !== null) {
                            RecojosGrandes::ponerRecibo($this->recojoId, $paquete->lote);
                        }
                    }

                    $primero = $paquete;
                }

                // Con el número de recibo ya puesto, que también va en la caja. En la misma transacción: si el pago no se
                // guarda, el registro tampoco
                if ($pagaRemitente) {
                    // El de uno que viaja, a la caja que se eligió: la de aquí, salvo que se diga la de allá
                    PagoRemitente::cobrar($paquete, $metodoPago, $destino !== null && ($data['pago_remitente_caja'] ?? null) !== 'destino' ? $origen : null);
                }

                // El pedido queda unido a su paquete, en la misma transacción: si otra persona ya lo registró, no se guarda
                // nada y se dice en ese paquete (App\Services\PedidosVendedor::registrar)
                if ($pedido > 0) {
                    PedidosVendedor::registrar($pedido, $paquete, 'data.paquetes.' . ($claves[$orden] ?? $orden) . '.destinatario_nombre');
                }

                if ($captura > 0) {
                    $this->capturasUsadas[$captura] = $paquete->getKey();
                }
            }

            return $primero;
        });
    }

    /**
     * Lo que cambió entre lo que se vio en la pantalla y el reparto final (otro registro se adelantó, o se entregó un
     * paquete mientras tanto): [nombre, antes, ahora], por paquete, para avisarlo.
     *
     * @var array<int, array{0: string, 1: string, 2: string}>
     */
    private array $cambiosDeCasillero = [];

    /** ¿Este registro repartió los casilleros? Entonces el aviso dice dónde guardar cada paquete. */
    private bool $repartido = false;

    /**
     * El casillero que la pantalla le mostró a cada paquete (por su clave del Repeater) en el último pedido, y con qué
     * datos ($claveVista): al guardar se compara con el reparto final, para avisar si cambió. Solo sirve para ese aviso.
     *
     * @var array<string, ?string>
     */
    public array $casillerosVistos = [];

    public ?string $claveVista = null;

    /** Al terminar cada pedido, lo que se le muestra a cada paquete (mira $casillerosVistos). */
    public function dehydrate(): void
    {
        if (! $this->casilleroAutomatico || ! is_array($this->data['paquetes'] ?? null)) {
            $this->casillerosVistos = [];
            $this->claveVista = null;

            return;
        }

        $reparto = CasillerosDelRegistro::reparto($this);
        $this->claveVista = $reparto['clave'];
        $this->casillerosVistos = array_map(fn (array $r): ?string => $r['codigo'], $reparto['reparto']);
    }

    /**
     * "Deshacer" del aviso de "Está lleno" (PackageResource::avisarLleno): en este registro, el casillero vuelve a
     * ofrecerse. En el mueble todavía no estaba marcado (se marca al guardar), así que no toca nada más.
     */
    #[On('casillero-deshacer')]
    public function deshacerCasilleroLleno(string $codigo): void
    {
        if (! Permisos::puede(Permisos::CASILLEROS)) {
            return;
        }

        $codigo = (string) Casilleros::normalizar($codigo);

        if (isset($this->llenosDesde[$codigo])) {
            unset($this->llenosDesde[$codigo]);
            CasillerosDelRegistro::olvidar($this);

            Notification::make()->title("{$codigo} vuelve a tener lugar")->success()->send();
        }
    }

    /**
     * Arriba: los pedidos que un vendedor anotó en su página (App\Services\PedidosVendedor) y un Excel con la lista de
     * paquetes. Los dos llenan la lista del registro, con lo demás de cada paquete en sus valores de siempre: se revisa,
     * se quitan los que no llegaron y se registra como siempre.
     */
    /** El texto de un botón: el de siempre y, en el celular, uno corto para que los tres entren en un renglón. */
    private static function rotulo(string $largo, string $corto): HtmlString
    {
        return new HtmlString('<span class="eb-r-pc">' . e($largo) . '</span><span class="eb-r-cel">' . e($corto) . '</span>');
    }

    protected function getHeaderActions(): array
    {
        $vendedores = PedidosVendedor::vendedoresConPedidos();

        return [
            // Registrar con la cámara del celular: abre este registro a los celulares (el QR, y «Ayudar a registrar» en
            // cada celular: Registrar entre varios). Si ya está abierto, muestra lo mismo
            Action::make('capturarConCelular')
                ->label(fn (): HtmlString => self::rotulo(filled($this->capturaToken) ? 'Sumar celulares' : 'Capturar con celulares', 'Celulares'))
                ->icon('heroicon-o-camera')
                ->color('gray')
                ->modalHeading('Capturar con celulares')
                ->modalWidth('md')
                ->mountUsing(fn () => $this->abrirCaptura())
                ->modalContent(fn () => view('filament.paquetes.captura-qr', $this->datosDelQr()))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Listo'),

            Action::make('traerPedidos')
                ->label(self::rotulo('Traer pedidos de un vendedor', 'Traer pedidos'))
                ->icon('heroicon-o-inbox-arrow-down')
                ->badge($vendedores !== [] ? (string) count($vendedores) : null)
                ->visible($vendedores !== [])
                ->modalHeading('Traer los pedidos que anotó un vendedor')
                ->modalDescription('Los vendedores anotan en su enlace los pedidos que van a traer. Elige el vendedor que está en el mostrador: sus pedidos pasan a la lista y él queda como remitente. Revisa cada paquete y quita los que no trajo.')
                ->modalSubmitActionLabel('Traer sus pedidos')
                ->form([
                    Forms\Components\Select::make('vendedor')
                        ->label('Vendedor')
                        ->options(fn (): array => PedidosVendedor::vendedoresConPedidos())
                        // El del celular del remitente, si ya se escribió; si hay uno solo, ese
                        ->default(fn (): ?int => PedidosVendedor::vendedorConPedidos($this->data['remitente_telefono'] ?? null)?->getKey()
                            ?? (count($vendedores) === 1 ? array_key_first($vendedores) : null))
                        ->searchable()
                        ->required()
                        ->validationMessages(['required' => 'Elige el vendedor.']),
                ])
                ->action(fn (array $data) => $this->traerPedidos((int) $data['vendedor'])),

            Action::make('subirExcel')
                ->label(self::rotulo('Subir Excel', 'Excel'))
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->modalHeading('Subir un Excel con los paquetes')
                ->modalDescription('Una fila por paquete, con el nombre del destinatario, su celular y qué es (la plantilla que bajan los vendedores en su enlace, u otro Excel con esas columnas). Los paquetes pasan a la lista; el remitente lo escribes tú.')
                ->modalSubmitActionLabel('Pasarlos a la lista')
                ->form([
                    Forms\Components\FileUpload::make('archivo')
                        ->label('Excel o CSV')
                        ->helperText('Hasta ' . PedidosVendedor::FILAS_EXCEL . ' filas y 1 MB.')
                        ->storeFiles(false)
                        ->required()
                        // Esta revisión va primero, para que el aviso salga en claro y en español
                        ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                            if ($value instanceof UploadedFile && ! in_array(strtolower($value->getClientOriginalExtension()), ['xlsx', 'xls', 'csv'], true)) {
                                $fail('Sube un archivo de Excel (.xlsx o .xls) o un .csv.');
                            }
                        })
                        ->maxSize(PedidosVendedor::KB_EXCEL),
                ])
                ->action(fn (array $data) => $this->subirExcel($data['archivo'] ?? null)),
        ];
    }

    /**
     * «Traer sus 12 pedidos», al lado del celular del remitente (PackageResource::form): si ese celular es de un vendedor
     * con pedidos anotados que todavía no están en la lista. Lleva el vendedor que mostraba: un segundo toque con la
     * pantalla vieja no trae los de otro.
     */
    public static function accionTraerDelRemitente(?string $telefono, mixed $pagina): ?FormAction
    {
        if (! $pagina instanceof self) {
            return null;
        }

        $vendedor = PedidosVendedor::vendedorConPedidos($telefono);

        if ($vendedor === null) {
            return null;
        }

        $enLaLista = $pagina->pedidosEnLaLista();
        $faltan = collect(PedidosVendedor::paraElRegistro($vendedor))->reject(fn (array $p): bool => in_array($p['pedido_id'], $enLaLista, true))->count();

        if ($faltan === 0) {
            return null;
        }

        return FormAction::make('traerDelRemitente')
            ->label($faltan === 1 ? 'Traer su pedido anotado' : "Traer sus {$faltan} pedidos anotados")
            ->icon('heroicon-m-inbox-arrow-down')
            ->color('primary')
            ->arguments(['vendedor' => $vendedor->getKey()])
            ->action(function (array $arguments, $livewire): void {
                if ($livewire instanceof self) {
                    $livewire->traerPedidos((int) ($arguments['vendedor'] ?? 0));
                }
            });
    }

    /** Los pedidos de un vendedor, a la lista; él queda como remitente. */
    protected function traerPedidos(int $vendedorId): void
    {
        abort_unless(static::getResource()::canCreate(), 403);

        $vendedor = \App\Models\Vendedor::query()->find($vendedorId);
        $pedidos = $vendedor !== null ? PedidosVendedor::paraElRegistro($vendedor) : [];

        if ($pedidos === []) {
            Notification::make()->title('Ese vendedor ya no tiene pedidos por traer')->warning()->send();

            return;
        }

        // El remitente es el vendedor. Si había otro escrito y ya hay paquetes en la lista, se avisa
        $antes = Telefono::normalizar($this->data['remitente_telefono'] ?? null);
        $otroRemitente = $antes !== null && $antes !== $vendedor->telefono && $this->pedidosEnLaLista() === [] && $this->paquetesConAlgo() !== [];
        $this->data['remitente_nombre'] = $vendedor->nombre;
        $this->data['remitente_telefono'] = Telefono::corto($vendedor->telefono);

        $agregados = $this->ponerPaquetes($pedidos);

        Notification::make()
            ->title($agregados === 1 ? 'Se trajo 1 pedido de ' . $vendedor->nombre : "Se trajeron {$agregados} pedidos de {$vendedor->nombre}")
            ->body(($agregados === 0 ? 'Ya estaban todos en la lista. ' : '')
                . 'Revisa cada paquete con el que trajo: quita los que no llegaron y cambia la tarifa de los más grandes.'
                . ($otroRemitente ? ' Ojo: el remitente cambió a ' . $vendedor->nombre . '.' : ''))
            ->success()
            ->duration(12000)
            ->send();
    }

    /** Un Excel con los paquetes, a la lista. Lo que no se pudo leer se dice, fila por fila. */
    protected function subirExcel(mixed $archivo): void
    {
        abort_unless(static::getResource()::canCreate(), 403);

        if (! $archivo instanceof UploadedFile) {
            Notification::make()->title('Elige el archivo de Excel')->warning()->send();

            return;
        }

        try {
            $filas = PedidosVendedor::leerExcel($archivo->getRealPath(), $archivo->getClientOriginalExtension());
        } catch (\RuntimeException $e) {
            Notification::make()->title('No se pudo leer el archivo')->body($e->getMessage())->danger()->send();

            return;
        }

        $paquetes = [];
        $errores = [];

        foreach ($filas as $fila) {
            $error = $fila['error'] ?? null;
            $datos = [];

            if ($error === null) {
                [$faltas, $datos] = PedidosVendedor::revisar($fila['nombre'], $fila['celular'], $fila['que_es']);
                $error = $faltas !== [] ? implode(' ', $faltas) : null;
            }

            if ($error !== null) {
                $errores[] = $fila['donde'] . ': ' . $error;

                continue;
            }

            $paquetes[] = [
                'destinatario_nombre' => $datos['destinatario_nombre'],
                'destinatario_telefono' => Telefono::corto($datos['destinatario_telefono']),
                'descripcion' => $datos['descripcion'],
            ];
        }

        $agregados = $paquetes !== [] ? $this->ponerPaquetes($paquetes) : 0;
        $aviso = Notification::make()
            ->title($agregados === 1 ? 'Se pasó 1 paquete a la lista' : "Se pasaron {$agregados} paquetes a la lista");

        if ($errores !== []) {
            $aviso->body((count($errores) === 1 ? 'No se pudo leer 1 fila: ' : 'No se pudieron leer ' . count($errores) . ' filas: ')
                . implode(' · ', array_slice($errores, 0, 8)) . (count($errores) > 8 ? ' …' : '') . (count($errores) === 1 ? ' Agrégalo a mano.' : ' Agrégalos a mano.'))
                ->warning()
                ->persistent();
        } else {
            $aviso->body('Escribe el remitente y revisa cada paquete antes de registrar.')->success()->duration(12000);
        }

        $aviso->send();
    }

    /**
     * Pone esos paquetes al final de la lista, con lo demás de cada uno en sus valores de siempre (la tarifa, el
     * casillero automático). Los paquetes vacíos de la lista (el primero, sin nada escrito) se van; un pedido que ya
     * está en la lista no se repite. Devuelve cuántos agregó.
     *
     * @param  array<int, array<string, mixed>>  $nuevos
     */
    protected function ponerPaquetes(array $nuevos, string $evento = 'registro-pedidos-traidos'): int
    {
        /** @var Repeater|null $lista */
        $lista = $this->form->getComponent(fn ($c): bool => $c instanceof Repeater && $c->getName() === 'paquetes');

        if ($lista === null) {
            return 0;
        }

        $items = $this->paquetesConAlgo();
        $ya = $this->pedidosEnLaLista();
        $yaFotos = $this->capturasEnLaLista();
        $agregados = 0;

        foreach ($nuevos as $datos) {
            if (isset($datos['pedido_id']) && in_array((int) $datos['pedido_id'], $ya, true)) {
                continue;
            }

            if (isset($datos['captura_id']) && in_array((int) $datos['captura_id'], $yaFotos, true)) {
                continue;
            }

            $uuid = $lista->generateUuid() ?? (string) Str::uuid();
            $items[$uuid] = [];
            $lista->state($items);
            $contenedor = $lista->getChildComponentContainer($uuid);
            $contenedor->fill();
            $items[$uuid] = array_merge((array) $contenedor->getRawState(), $datos);
            $agregados++;
        }

        // Siempre queda al menos un paquete en la lista
        if ($items === []) {
            return 0;
        }

        $lista->state($items);
        CasillerosDelRegistro::olvidar($this);
        $this->dispatch($evento);

        // «Traer sus 2 pedidos anotados», al lado del celular, se armó antes en este mismo pedido al servidor (Filament
        // lo guarda): se arma de nuevo, para que la pantalla no lo siga ofreciendo
        $this->form->getComponent(fn ($c): bool => $c instanceof Forms\Components\TextInput && $c->getName() === 'remitente_telefono')
            ?->cacheHintActions();

        return $agregados;
    }

    /** Los paquetes de la lista que tienen algo escrito (o vienen de un pedido). */
    private function paquetesConAlgo(): array
    {
        return array_filter((array) ($this->data['paquetes'] ?? []), fn ($p): bool => is_array($p) && (
            filled($p['destinatario_nombre'] ?? null) || filled($p['destinatario_telefono'] ?? null)
            // «Varios» solo no cuenta: en el celular viene puesto
            || ! in_array($p['descripcion'] ?? null, [null, '', CapturaEtiquetas::DESCRIPCION], true) || filled($p['pedido_id'] ?? null) || filled($p['captura_id'] ?? null)));
    }

    /** @return array<int, int> las fotos del celular que ya están en la lista */
    protected function capturasEnLaLista(): array
    {
        return array_values(array_map('intval', array_filter(array_column(array_filter((array) ($this->data['paquetes'] ?? []), 'is_array'), 'captura_id'))));
    }

    // ── Registrar con la cámara del celular (App\Services\CapturaEtiquetas) ────────────────────────────────────────────

    /**
     * Al abrir la página: si esta persona tenía un registro con el celular conectado (la página se recargó, o se volvió
     * a ella), sigue ese, y lo que ya se había fotografiado vuelve a la lista. Nunca frena la página.
     */
    private function retomarCaptura(): void
    {
        try {
            CapturaEtiquetas::olvidarViejas();

            $conexion = CapturaEtiquetas::retomar(auth()->user());

            if ($conexion === null) {
                return;
            }

            $this->capturaToken = $conexion->token;
            $fotos = CapturaEtiquetas::porTraer($conexion);

            Notification::make()
                ->title('El celular sigue conectado a este registro')
                ->body($fotos > 0
                    ? ($fotos === 1 ? 'La foto que ya habías tomado vuelve a la lista en unos segundos.' : "Las {$fotos} fotos que ya habías tomado vuelven a la lista en unos segundos.")
                    : 'Lo que fotografíes llega a esta lista. Para soltarlo, toca «Terminar».')
                ->info()
                ->send();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** «Capturar con celulares»: la conexión de este registro (una nueva, o la que ya tenía). */
    public function abrirCaptura(): void
    {
        abort_unless(static::getResource()::canCreate(), 403);

        if (CapturaEtiquetas::deLaPc($this->capturaToken, auth()->user()) === null) {
            $this->capturaToken = CapturaEtiquetas::abrir(auth()->user())->token;
        }
    }

    /** Lo que muestra la ventana del QR. */
    private function datosDelQr(): array
    {
        $conexion = CapturaEtiquetas::deLaPc($this->capturaToken, auth()->user());
        $url = $conexion !== null ? CapturaEtiquetas::url($conexion) : null;

        return [
            'url' => $url,
            'qr' => $url !== null ? PantallaMostrador::qr($url) : null,
            'lee' => LecturaEtiquetas::activa(),
        ];
    }

    /**
     * Lo que llegó del celular, a la lista: cada foto nueva es un paquete al final, con lo que se leyó y «Varios» en qué
     * es, y lo que el celular deshizo sale. La llama la página (public/js/registro-camara.js) solo cuando hay algo: así
     * el formulario no se vuelve a dibujar cada 2 segundos.
     */
    public function traerCapturas(): void
    {
        abort_unless(static::getResource()::canCreate(), 403);

        $conexion = CapturaEtiquetas::deLaPc($this->capturaToken, auth()->user());

        if ($conexion === null) {
            $this->capturaToken = null;

            return;
        }

        $quitar = CapturaEtiquetas::porQuitar($conexion);

        if ($quitar !== []) {
            $quitados = $this->quitarCapturas($quitar);
            CapturaEtiquetas::quitadas($conexion, $quitar);

            if ($quitados > 0) {
                Notification::make()
                    ->title($quitados === 1 ? 'Se quitó un paquete de la lista' : "Se quitaron {$quitados} paquetes de la lista")
                    ->body('Lo deshicieron en el celular.')
                    ->info()
                    ->send();
            }
        }

        $nuevas = CapturaEtiquetas::tomar($conexion);

        if ($nuevas->isEmpty()) {
            return;
        }

        // La tarifa del último paquete de la lista, como «Agregar paquete»: casi siempre es la misma
        $tarifa = $this->tarifaDelUltimo();

        $this->ponerPaquetes($nuevas->map(fn (Captura $captura): array => CapturaEtiquetas::paraLaLista($captura)
            + ($tarifa !== null ? ['costo_almacenaje' => $tarifa] : []))->all(), 'registro-capturas-traidas');
    }

    /** «Terminar»: lo que ya llegó pasa a la lista y el celular deja de mandar fotos a este registro. */
    public function terminarCaptura(): void
    {
        abort_unless(static::getResource()::canCreate(), 403);

        $conexion = CapturaEtiquetas::deLaPc($this->capturaToken, auth()->user());

        if ($conexion !== null) {
            $this->traerCapturas();
            CapturaEtiquetas::cerrar($conexion);
        }

        $this->capturaToken = null;

        Notification::make()->title('Listo: el celular ya no manda fotos a este registro')->success()->send();
    }

    /** Saca de la lista los paquetes de esas fotos. Siempre queda al menos uno. Devuelve cuántos sacó. */
    private function quitarCapturas(array $ids): int
    {
        /** @var Repeater|null $lista */
        $lista = $this->form->getComponent(fn ($c): bool => $c instanceof Repeater && $c->getName() === 'paquetes');

        if ($lista === null) {
            return 0;
        }

        $items = (array) ($this->data['paquetes'] ?? []);
        $quedan = array_filter($items, fn ($p): bool => ! (is_array($p) && in_array((int) ($p['captura_id'] ?? 0), $ids, true)));
        $quitados = count($items) - count($quedan);

        if ($quitados === 0) {
            return 0;
        }

        if ($quedan === []) {
            $uuid = $lista->generateUuid() ?? (string) Str::uuid();
            $quedan[$uuid] = [];
            $lista->state($quedan);
            $contenedor = $lista->getChildComponentContainer($uuid);
            $contenedor->fill();
            $quedan[$uuid] = (array) $contenedor->getRawState();
        }

        $lista->state($quedan);
        CasillerosDelRegistro::olvidar($this);

        return $quitados;
    }

    /** La tarifa del último paquete de la lista, si tiene. */
    private function tarifaDelUltimo(): mixed
    {
        $items = array_values(array_filter((array) ($this->data['paquetes'] ?? []), 'is_array'));
        $ultimo = $items !== [] ? $items[count($items) - 1] : [];

        return filled($ultimo['costo_almacenaje'] ?? null) ? $ultimo['costo_almacenaje'] : null;
    }

    /**
     * Ya registrado: cada foto queda unida a su paquete y se borra. Sin «Registrar y empezar otro recibo», el celular se
     * suelta, salvo que hayan llegado fotos después de la última pregunta de esta página: esas vuelven a la lista al abrir
     * Registrar paquete de nuevo, y se avisa. Nunca frena el registro.
     */
    private function capturasAlRegistrar(): void
    {
        if ($this->capturaToken === null) {
            return;
        }

        try {
            $conexion = CapturaEtiquetas::deLaPc($this->capturaToken, auth()->user());
            $pendientes = $conexion !== null ? CapturaEtiquetas::alRegistrar($conexion, $this->capturasUsadas, cerrar: ! $this->otroRecibo) : 0;

            if (! $this->otroRecibo && $pendientes > 0) {
                Notification::make()
                    ->title($pendientes === 1 ? 'Llegó una foto del celular después de registrar' : "Llegaron {$pendientes} fotos del celular después de registrar")
                    ->body('Abre Registrar paquete otra vez: vuelven a la lista.')
                    ->warning()
                    ->persistent()
                    ->send();
            }
        } catch (\Throwable $e) {
            report($e);
        }

        if (! $this->otroRecibo) {
            $this->capturaToken = null;
        }
    }

    /** @return array<int, int> los pedidos que ya están en la lista */
    protected function pedidosEnLaLista(): array
    {
        return array_values(array_map('intval', array_filter(array_column(array_filter((array) ($this->data['paquetes'] ?? []), 'is_array'), 'pedido_id'))));
    }

    /**
     * Abajo: registrar (dice cuántos), agregar otro paquete (el mismo botón de la lista, que trae la tarifa del anterior)
     * y, como siempre, registrar y empezar otro recibo, y cancelar.
     */
    protected function getFormActions(): array
    {
        return [
            $this->getCreateFormAction()->label(function (): HtmlString {
                $cuantos = count(array_filter((array) ($this->data['paquetes'] ?? []), 'is_array'));

                return $cuantos > 1 ? self::rotulo("Registrar {$cuantos} paquetes", "Registrar {$cuantos}") : self::rotulo('Registrar el paquete', 'Registrar');
            }),
            Action::make('agregarPaquete')
                ->label(self::rotulo('Agregar paquete', 'Agregar otro'))
                ->icon('heroicon-o-plus')
                ->color('gray')
                ->alpineClickHandler("\$wire.mountFormComponentAction('data.paquetes', 'add')"),
            ...(static::canCreateAnother() && $this->recojoId === null ? [$this->getCreateAnotherFormAction()->label(self::rotulo('Registrar y empezar otro recibo', 'Registrar y otro recibo'))->extraAttributes(['class' => 'eb-registro-secundario'])] : []),
            $this->getCancelFormAction()->extraAttributes(['class' => 'eb-registro-secundario']),
        ];
    }

    /** Los paquetes que guardó este registro (en un recojo grande, solo los de esta tanda). */
    private function paquetesRegistrados()
    {
        return Package::query()->whereKey($this->idsRegistrados ?: [$this->record->getKey()])->orderBy('id');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        if ($this->recojoId !== null) {
            $tanda = count($this->idsRegistrados);
            $recojo = $this->recojo();

            return ($tanda === 1 ? 'Tanda registrada: 1 paquete' : "Tanda registrada: {$tanda} paquetes")
                . ($recojo ? ' · van ' . RecojosGrandes::cuenta($recojo) : '');
        }

        $total = Package::delRecibo($this->record->lote)->count();

        return $total > 1
            ? "Recibo {$this->record->lote} registrado: {$total} paquetes"
            : "Paquete registrado. Código: {$this->record->codigo}";
    }

    /**
     * Con el casillero automático, el aviso dice además dónde guardar cada paquete ("Guárdalos: B4 → María · C8 → Juan
     * y Pedro") y se queda más tiempo. Si el reparto final cambió lo que se veía (otro registro se adelantó), lo dice.
     */
    protected function getCreatedNotification(): ?Notification
    {
        $aviso = parent::getCreatedNotification();

        if ($aviso === null) {
            return null;
        }

        $paquetes = $this->paquetesRegistrados()
            ->with('sucursal:id,nombre')
            ->get(['destinatario_nombre', 'ubicacion', 'remitente_pago', 'remitente_pago_metodo', 'estado', 'sucursal_id', 'enviado_a']);
        $partes = [];
        [$seEnvian, $deAqui] = $paquetes->partition(fn (Package $p): bool => EnvioAOtroLugar::enviado($p));
        [$viajan, $seQuedan] = $deAqui->partition(fn (Package $p): bool => $p->enCamino());

        if ($this->repartido && $seQuedan->isNotEmpty()) {
            $texto = Casilleros::dondeGuardarlos($seQuedan->map(fn (Package $p): array => [
                'codigo' => $p->ubicacion,
                'nombre' => (string) $p->destinatario_nombre,
            ])->all());

            $texto .= '.';

            // Sin adivinar por qué (otro registro, un paquete que salió): lo cierto es que cambió
            foreach ($this->cambiosDeCasillero as [$nombre, $antes, $ahora]) {
                $texto .= ' Ojo: ' . ($nombre !== '' ? "{$nombre} va" : 'va') . " a {$ahora}, no a {$antes} como decía la pantalla.";
            }

            $partes[] = $texto;
        }

        // Los que se recogen en otra sucursal no se guardan aquí (App\Services\Traslados)
        foreach ($viajan->groupBy(fn (Package $p): string => (string) $p->sucursal?->nombre) as $sucursal => $suyos) {
            $partes[] = ($suyos->count() === 1 ? 'Viaja' : 'Viajan') . " a {$sucursal}: "
                . Casilleros::enLista($suyos->map(fn (Package $p): string => (string) strtok((string) $p->destinatario_nombre, ' '))->unique()->all())
                . '. No ' . ($suyos->count() === 1 ? 'lo guardes' : 'los guardes') . ' aquí: el aviso sale cuando ' . ($suyos->count() === 1 ? 'llegue' : 'lleguen') . '.';
        }

        // Los que se despachan por flota (App\Services\EnvioAOtroLugar)
        foreach ($seEnvian->groupBy('enviado_a') as $lugar => $suyos) {
            $partes[] = ($suyos->count() === 1 ? 'Se envía' : 'Se envían') . " a {$lugar}: "
                . Casilleros::enLista($suyos->map(fn (Package $p): string => (string) strtok((string) $p->destinatario_nombre, ' '))->unique()->all())
                . '. No se le avisa al destinatario.';
        }

        // Lo que pagó el remitente, que ya está en la caja
        $pagados = $paquetes->filter(fn (Package $p): bool => PagoRemitente::pagado($p));

        if ($pagados->isNotEmpty()) {
            $partes[] = 'Cobrado al remitente: ' . CobroDomicilio::bs((float) $pagados->sum('remitente_pago'))
                . ($pagados->first()->remitente_pago_metodo === 'qr' ? ' por QR.' : ' en efectivo.');
        }

        return $partes === [] ? $aviso : $aviso->body(implode(' ', $partes))->duration(20000);
    }

    protected function getRedirectUrl(): string
    {
        if ($this->recojoId !== null) {
            return PaginaRecojoGrande::getUrl();
        }

        return $this->getResource()::getUrl('index');
    }

    protected function afterCreate(): void
    {
        $this->capturasAlRegistrar();

        if ($this->esDevolucion) {
            // Quien la deja no es un vendedor, y a la vendedora no se le manda la plantilla: se le avisa a mano
            $this->imprimirTickets();
            Notification::make()
                ->title('Devolución registrada')
                ->body('Espera en ' . DevolucionesVendedora::LUGAR . '. Avísale a la vendedora desde Paquetes, con «Avisar a la vendedora».')
                ->success()
                ->duration(15000)
                ->send();
        } elseif ($this->recojoId !== null) {
            // Una tanda de un recojo grande: sus talones y los avisos de sus destinatarios. El comprobante, «Recibimos
            // sus paquetes» y anotarlo como vendedor, al terminar el recojo (App\Services\RecojosGrandes::terminar)
            $this->imprimirTickets();
            $this->avisarDestinatarios();
        } else {
            $this->anotarVendedor();
            $this->imprimirTickets();
            // El remitente está en el mostrador: su comprobante entra a la cola antes que los avisos
            $this->enviarComprobanteAlRemitente();
            $this->avisarDestinatarios();
        }

        // El check verde de «salió bien» (public/js/efectos.js). Sin «Registrar y empezar otro recibo», la pantalla
        // vuelve a la lista: lo muestra la página que se abre
        $cuantos = $this->recojoId !== null ? count($this->idsRegistrados) : Package::delRecibo($this->record->lote)->count();
        Exito::mostrar($this, $cuantos === 1 ? 'Registrado' : "{$cuantos} registrados", seVa: ! $this->otroRecibo);
    }

    /**
     * El remitente queda en Vendedores, con su enlace privado (App\Services\EnlaceVendedor). Nunca frena el
     * registro: si falla, se anota igual al armar su comprobante en PDF.
     */
    private function anotarVendedor(): void
    {
        try {
            Vendedor::delPaquete($this->record);
        } catch (\Throwable $e) {
            report($e);
        }

        // «Recibimos sus paquetes», en el celular del vendedor, si activó los avisos de su página: uno por recibo
        AvisosVendedor::alRegistrar($this->record);
    }

    /**
     * Imprime los talones y, si se eligió, el ticket del remitente. Si falla, el registro
     * ya quedó guardado: solo se avisa para reimprimir desde la lista.
     */
    private function imprimirTickets(): void
    {
        if (!config('encarbox.imprimir_al_registrar')) {
            return;
        }

        try {
            TicketTermico::imprimir(
                $this->recojoId !== null
                    ? $this->paquetesRegistrados()->with('registradoPor')->get()
                    : TicketTermico::paquetesDelRecibo($this->record),
                conRecibo: $this->imprimirComprobante,
            );
        } catch (\Throwable $e) {
            report($e);

            Notification::make()
                ->title('El paquete se registró, pero no se pudo imprimir')
                ->body('Revisa que la impresora esté encendida y con papel, y usa "Reimprimir" en la lista.')
                ->danger()
                ->persistent()
                ->send();
        }
    }

    /**
     * API oficial (V2): deja en cola el comprobante del remitente, si se marcó en el registro
     * (cada envío se paga, y en el mostrador el remitente ya se lleva el ticket impreso). Es uno por
     * recibo, con el PDF de todos sus paquetes. El interruptor WHATSAPP_COMPROBANTE_REMITENTE es el
     * permiso general: su plantilla se aprueba aparte en Meta.
     */
    private function enviarComprobanteAlRemitente(): void
    {
        if (! $this->comprobantePorWhatsapp || ! PackageResource::comprobantePorWhatsappDisponible()) {
            return;
        }

        if (blank($this->record->remitente_telefono)) {
            return;
        }

        // Queda anotado que se pidió: si no llega, el panel lo avisa
        ComprobanteRemitente::pedir($this->record);

        EnviarComprobanteRemitente::dispatch($this->record->id);
    }

    /**
     * API oficial (V2): deja en cola un aviso por cada paquete del recibo.
     * Se envía en segundo plano, así el registro y la impresión no esperan.
     */
    private function avisarDestinatarios(): void
    {
        if (!config('encarbox.whatsapp_api_enabled')) {
            return;
        }

        // Queda anotado que se pidió avisarle: si el aviso no llega, el panel lo muestra arriba. A los que viajan a otra
        // sucursal se les avisa cuando llegan (App\Services\Traslados::recibir)
        $this->paquetesRegistrados()
            ->where('estado', 'pendiente')
            ->whereNotNull('destinatario_telefono')
            ->get()
            ->each(function (Package $paquete): void {
                AvisoDestinatario::pedir($paquete);
                EnviarAvisoWhatsapp::dispatch($paquete->id);
            });
    }
}