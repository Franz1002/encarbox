<?php

namespace App\Filament\Resources\PackageResource\Pages;

use App\Filament\Resources\PackageResource;
use App\Models\Package;
use App\Models\Vendedor;
use App\Services\AvisoDestinatario;
use App\Services\Avisos\AvisosVendedor;
use App\Services\Casilleros;
use App\Services\CobroDomicilio;
use App\Services\ComprobanteRemitente;
use App\Services\PagoRemitente;
use App\Services\PedidosVendedor;
use App\Services\TicketTermico;
use App\Support\CasillerosDelRegistro;
use App\Support\OpcionesRegistro;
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
use Illuminate\Validation\ValidationException;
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

    private bool $comprobantePorWhatsapp = false;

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

    public function mount(): void
    {
        $this->casilleroAutomatico = Casilleros::activos();

        parent::mount();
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

        // Se recuerda para el próximo registro de esta persona (solo las casillas que vio)
        OpcionesRegistro::recordar(auth()->user(), array_filter([
            'imprimir' => $data['imprimir_comprobante'] ?? null,
            'whatsapp' => $data['comprobante_whatsapp'] ?? null,
        ], fn ($valor): bool => $valor !== null));

        // Con el casillero automático (App\Services\Casilleros), el reparto final se hace en fila, con cómo está el mueble
        // en ese momento: si dos personas registran a la vez, nadie se lleva el mismo último lugar. Un paquete en
        // "Automático" nunca se guarda como "AUTO", aunque la página haya llegado armada a mano
        $hayAutomatico = collect($data['paquetes'])->contains(fn (array $p): bool => ($p['ubicacion'] ?? null) === Casilleros::AUTOMATICO);

        if (Casilleros::armados() && ($this->casilleroAutomatico || $hayAutomatico)) {
            $this->repartido = true;
            // Lo que mostraba la pantalla vale para el aviso solo si en este pedido no cambió ningún dato del reparto
            // (un campo que se envía junto con "Crear" cambia el casillero sin que la pantalla lo haya mostrado)
            $mismaPantalla = $this->claveVista !== null && $this->claveVista === CasillerosDelRegistro::clave($this);
            $paquetes = (array) ($this->data['paquetes'] ?? []);

            return Casilleros::enFila(function () use ($data, $mismaPantalla, $paquetes): Model {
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
            });
        }

        // Con el mueble armado pero el automático apagado, lo escrito se guarda bien escrito ("b-12" → B12): si no,
        // no contaría en su casillero
        $casilleros = Casilleros::armados()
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
        return DB::transaction(function () use ($data, $casilleros) {
            $comunes = [
                'remitente_nombre' => $data['remitente_nombre'],
                'remitente_telefono' => $data['remitente_telefono'],
                'remitente_confirmo_whatsapp' => $data['remitente_confirmo_whatsapp'] ?? false,
                'registrado_por' => auth()->id(),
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

                // No es una columna: dice si el remitente paga el almacenaje de este paquete ahora
                $pagaRemitente = (bool) ($datosPaquete['pago_remitente'] ?? false);
                unset($datosPaquete['pago_remitente']);

                if ($pagaRemitente && ! is_string($metodoPago)) {
                    throw ValidationException::withMessages(['data.pago_remitente_metodo' => 'Elige cómo pagó el remitente.']);
                }

                $paquete = Package::create(array_merge(
                    $comunes,
                    $datosPaquete,
                    ['lote' => $primero?->lote]
                ));

                if (!$primero) {
                    $paquete->update([
                        'lote' => 'R-' . str_pad((string) $paquete->id, 5, '0', STR_PAD_LEFT),
                    ]);
                    $primero = $paquete;
                }

                // Con el número de recibo ya puesto, que también va en la caja. En la misma transacción: si el pago no se
                // guarda, el registro tampoco
                if ($pagaRemitente) {
                    PagoRemitente::cobrar($paquete, $metodoPago);
                }

                // El pedido queda unido a su paquete, en la misma transacción: si otra persona ya lo registró, no se guarda
                // nada y se dice en ese paquete (App\Services\PedidosVendedor::registrar)
                if ($pedido > 0) {
                    PedidosVendedor::registrar($pedido, $paquete, 'data.paquetes.' . ($claves[$orden] ?? $orden) . '.destinatario_nombre');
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
    protected function getHeaderActions(): array
    {
        $vendedores = PedidosVendedor::vendedoresConPedidos();

        return [
            Action::make('traerPedidos')
                ->label('Traer pedidos de un vendedor')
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
                ->label('Subir Excel')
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
    protected function ponerPaquetes(array $nuevos): int
    {
        /** @var Repeater|null $lista */
        $lista = $this->form->getComponent(fn ($c): bool => $c instanceof Repeater && $c->getName() === 'paquetes');

        if ($lista === null) {
            return 0;
        }

        $items = $this->paquetesConAlgo();
        $ya = $this->pedidosEnLaLista();
        $agregados = 0;

        foreach ($nuevos as $datos) {
            if (isset($datos['pedido_id']) && in_array((int) $datos['pedido_id'], $ya, true)) {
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
        $this->dispatch('registro-pedidos-traidos');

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
            || filled($p['descripcion'] ?? null) || filled($p['pedido_id'] ?? null)));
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
            $this->getCreateFormAction()->label(function (): string {
                $cuantos = count(array_filter((array) ($this->data['paquetes'] ?? []), 'is_array'));

                return $cuantos > 1 ? "Registrar {$cuantos} paquetes" : 'Registrar el paquete';
            }),
            Action::make('agregarPaquete')
                ->label('Agregar paquete')
                ->icon('heroicon-o-plus')
                ->color('gray')
                ->alpineClickHandler("\$wire.mountFormComponentAction('data.paquetes', 'add')"),
            ...(static::canCreateAnother() ? [$this->getCreateAnotherFormAction()->label('Registrar y empezar otro recibo')->extraAttributes(['class' => 'eb-registro-secundario'])] : []),
            $this->getCancelFormAction()->extraAttributes(['class' => 'eb-registro-secundario']),
        ];
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        $total = Package::where('lote', $this->record->lote)->count();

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

        $paquetes = Package::query()->where('lote', $this->record->lote)->orderBy('id')
            ->get(['destinatario_nombre', 'ubicacion', 'remitente_pago', 'remitente_pago_metodo']);
        $partes = [];

        if ($this->repartido) {
            $texto = Casilleros::dondeGuardarlos($paquetes->map(fn (Package $p): array => [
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
        return $this->getResource()::getUrl('index');
    }

    protected function afterCreate(): void
    {
        $this->anotarVendedor();
        $this->imprimirTickets();
        $this->enviarWhatsapp();
        // El remitente está en el mostrador: su comprobante entra a la cola antes que los avisos
        $this->enviarComprobanteAlRemitente();
        $this->avisarDestinatarios();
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
                TicketTermico::paquetesDelRecibo($this->record),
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

    private function enviarWhatsapp(): void
    {
        if (!config('encarbox.whatsapp_enabled')) {
            return;
        }

        $enviado = $this->record->enviarConfirmacionARemitenteSiAplica();

        if ($enviado) {
            Notification::make()
                ->title('Comprobante enviado al remitente por WhatsApp')
                ->success()
                ->send();
        } elseif ($this->record->remitente_confirmo_whatsapp) {
            Notification::make()
                ->title('El paquete se registró, pero el WhatsApp no pudo enviarse')
                ->body('Verifica el número o reenvía manualmente desde el listado.')
                ->warning()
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

        // Queda anotado que se pidió avisarle: si el aviso no llega, el panel lo muestra arriba
        Package::where('lote', $this->record->lote)
            ->whereNotNull('destinatario_telefono')
            ->get()
            ->each(function (Package $paquete): void {
                AvisoDestinatario::pedir($paquete);
                EnviarAvisoWhatsapp::dispatch($paquete->id);
            });
    }
}