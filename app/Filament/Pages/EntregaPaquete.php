<?php

namespace App\Filament\Pages;

use App\Jobs\AgradecerEntrega;
use App\Models\Movimiento;
use App\Models\Package;
use App\Services\Avisos\AvisosVendedor;
use App\Services\Casilleros;
use App\Services\Traslados;
use App\Services\CobroDomicilio;
use App\Services\DevolucionDomicilio;
use App\Services\ListaEntregas;
use App\Services\TicketTermico;
use App\Services\UbicacionEnVivo;
use App\Support\Exito;
use App\Support\CodigoEscaneado;
use App\Support\EstadoDomicilio;
use App\Support\Permisos;
use App\Support\Telefono;
use Filament\Notifications\Actions\Action as NotificationAction;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\On;

class EntregaPaquete extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-truck';
    protected static ?string $navigationLabel = 'Entregar paquete';
    protected static ?int $navigationSort = 1;
    protected static ?string $title = 'Entregar paquete';

    protected static string $view = 'filament.pages.entrega-paquete';

    public string $busqueda = 'ENB-';
    public ?Package $paquete = null;
    public string $telefonoVerificacion = '';
    public bool $ocultarSugerencias = false;

    // Quién retira
    public string $quienRetira = 'destinatario'; // destinatario | otro
    public string $retiraNombre = '';
    public string $retiraCi = '';

    // Cobro al destinatario: almacenaje (editable con motivo) y domicilio
    public string $metodoCobro = 'efectivo';     // efectivo | qr
    public bool $cobroConfirmado = false;
    public bool $editarAlmacenaje = false;
    public string $almacenajeMonto = '';
    public string $almacenajeMotivo = '';
    public string $domicilioRepartidorId = '';
    public string $domicilioMonto = '';

    // La devolución del domicilio (App\Services\DevolucionDomicilio): pagó la entrega a domicilio y lo recoge
    // aquí. Se le devuelve al entregarlo, en efectivo o por transferencia ("qr": sale de la cuenta del banco)
    public string $metodoDevolucion = 'efectivo';
    public bool $devolucionConfirmada = false;

    // Si se abrió desde el mapa de domicilios o desde Mi ruta, al entregar se vuelve ahí
    public bool $volverAlMapa = false;
    public bool $volverARuta = false;

    // Dónde está el celular, en una entrega a domicilio. Los va poniendo la página mientras está abierta
    // (lugarDeEntrega, en public/js/ubicacion-en-vivo.js) y llegan con "Confirmar entrega"
    public ?float $entregaLat = null;
    public ?float $entregaLng = null;
    public ?int $entregaExactitud = null;

    /**
     * La abre quien entrega en la oficina (administrador y caja) y quien reparte (administrador y repartidor).
     * Qué puede entregar cada uno lo dicen alcance() y sinPermisoParaEntregar() (App\Support\Permisos).
     */
    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::REGISTRAR) || Permisos::puede(Permisos::REPARTIR);
    }

    /**
     * En el menú, para quien atiende la oficina. El repartidor llega desde cada parada de Mi ruta; sin
     * esto, además, al iniciar sesión caería aquí (Filament abre el primer acceso del menú) y no en Mi ruta.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return Permisos::puede(Permisos::REGISTRAR);
    }

    public function mount(): void
    {
        $this->busqueda = 'ENB-';

        // Desde el mapa de domicilios llega con ?paquete=ID y el paquete se abre directo
        $id = (int) request()->query('paquete');

        if ($id > 0) {
            $this->volverAlMapa = request()->query('desde') === 'mapa';
            $this->volverARuta = request()->query('desde') === 'ruta';
            $this->seleccionar($id);
        }
    }

    /**
     * Mientras se escribe, lo escrito no se toca: la respuesta del servidor llega cuando la persona ya escribió más, y si
     * el servidor lo hubiera cambiado (las mayúsculas, el ENB- de adelante), Livewire pondría en el buscador lo de la
     * respuesta y se borraba lo escrito mientras tanto (lo vio Franz el 28 de noviembre). Se completa al sugerir y al
     * buscar (busquedaCompleta()).
     */
    public function updatedBusqueda(): void
    {
        $this->paquete = null;
        $this->ocultarSugerencias = false;
    }

    /**
     * Lo del buscador, en mayúsculas y con el ENB- adelante. Si se escanea el adhesivo (REF-0457) se deja tal cual. Lo
     * que escribe un lector USB con otro teclado ("REF'0457", "ENB'K3A7UV") lo entiende buscar() (App\Support\CodigoEscaneado)
     */
    private function busquedaCompleta(): string
    {
        $valor = strtoupper(trim($this->busqueda));

        if ($valor !== '' && ! str_starts_with($valor, 'REF') && ! str_starts_with($valor, 'ENB-')) {
            $valor = 'ENB-' . $valor;
        }

        return $valor;
    }

    // Si cambia un monto, hay que volver a confirmar el cobro
    public function updatedAlmacenajeMonto(): void
    {
        $this->cobroConfirmado = false;
    }

    public function updatedDomicilioMonto(): void
    {
        $this->cobroConfirmado = false;
    }

    public function getSugerenciasProperty()
    {
        // Con el talón (REF-0457) no se esconden: ningún número de paquete empieza así, y uno que lleva "REF" adentro
        // ("ENB-REF2AB") se tiene que poder sugerir
        $valor = $this->busquedaCompleta();

        if ($this->ocultarSugerencias || strlen($valor) <= 4) {
            return collect();
        }

        return $this->alcance()
            ->where('estado', 'pendiente')
            ->where('codigo', 'like', $valor . '%')
            ->limit(5)
            ->get();
    }

    /**
     * Quién puede llevar el paquete a domicilio: el administrador elige entre los que reparten
     * (administradores y repartidores); el repartidor lo lleva él mismo.
     */
    public function getRepartidoresProperty()
    {
        if (! Permisos::esAdmin()) {
            return collect([auth()->id() => auth()->user()?->name]);
        }

        return Permisos::repartidores()->pluck('name', 'id');
    }

    /** Para la pantalla: null si esta persona puede confirmar la entrega del paquete abierto; si no, por qué. */
    public function getSinPermisoEntregaProperty(): ?string
    {
        return $this->paquete ? $this->sinPermisoParaEntregar($this->paquete) : null;
    }

    /**
     * Los otros paquetes que esperan para el mismo destinatario (el mismo celular), para entregárselos juntos: el
     * número de su talón y su casillero, o que va en camino. Cada uno se abre tocándolo (seleccionar(), con el mismo
     * alcance que el buscador): el buscador no entiende "#1025". Solo en la oficina (quien registra): el repartidor
     * ve lo suyo en Mi ruta.
     *
     * @return array<int, array{id: int, talon: string, casillero: ?string, enRuta: bool}>
     */
    public function getOtrosDelDestinatarioProperty(): array
    {
        $paquete = $this->paquete;

        if ($paquete === null || $paquete->estado !== 'pendiente' || blank($paquete->destinatario_telefono) || ! Permisos::puede(Permisos::REGISTRAR)) {
            return [];
        }

        return Package::query()
            ->where('estado', 'pendiente')
            ->where('destinatario_telefono', $paquete->destinatario_telefono)
            ->whereKeyNot($paquete->getKey())
            ->orderBy('id')
            ->limit(10)
            ->get(['id', 'ubicacion', 'domicilio', 'domicilio_estado'])
            ->map(fn (Package $otro): array => [
                'id' => (int) $otro->id,
                'talon' => ListaEntregas::numero($otro),
                'casillero' => filled($otro->ubicacion) ? (string) $otro->ubicacion : null,
                'enRuta' => Casilleros::vaEnRuta($otro),
            ])
            ->all();
    }

    /**
     * Los paquetes que esta persona puede abrir aquí. Quien entrega en la oficina, todos. El repartidor,
     * solo sus domicilios: los pagados que están por salir o en camino y los que se cobran en la puerta. No ve los
     * datos de otros clientes.
     */
    private function alcance(): Builder
    {
        $consulta = Package::query();

        if (Permisos::puede(Permisos::REGISTRAR)) {
            return $consulta;
        }

        // También los suyos sin pagar que se cobran al entregar (CobroDomicilio::seCobraEnLaPuerta)
        return $consulta
            ->where('domicilio', true)
            ->where('domicilio_repartidor_id', auth()->id())
            ->where(fn (Builder $q) => $q->whereIn('domicilio_estado', EstadoDomicilio::EN_RUTA)
                ->orWhere(fn (Builder $q) => $q->whereIn('domicilio_estado', CobroDomicilio::SE_CONFIRMA)->whereNotNull('domicilio_monto')));
    }

    /**
     * null si esta persona puede confirmar la entrega de este paquete; si no, lo que se le explica.
     * En la oficina entregan caja y el administrador. Un domicilio lo entrega quien reparte: el
     * repartidor, solo los suyos (Permisos::puedeRepartir).
     */
    private function sinPermisoParaEntregar(Package $paquete): ?string
    {
        // Viaja entre oficinas (App\Services\Traslados): primero se recibe, y recién ahí corre el almacenaje
        if ($paquete->enCamino()) {
            return Traslados::enCaminoA($paquete) . '. ' . (Traslados::puedeRecibir($paquete)
                ? 'Si ya llegó, recíbelo primero en Traslados.'
                : 'Se entrega allá, cuando lo reciban.');
        }

        if (! $paquete->domicilio) {
            return Permisos::puede(Permisos::REGISTRAR) ? null : 'Las entregas en la oficina las hacen caja y los administradores.';
        }

        // Lo pagado lo entrega quien reparte; lo que se cobra en la puerta, también (28 de noviembre)
        if (Permisos::puedeRepartir($paquete) || Permisos::puedeCobrarEnLaPuerta($paquete)) {
            return null;
        }

        // Ya pagado y sin salir: si el cliente lo recoge aquí, se pasa a la oficina y se le devuelve el domicilio
        if (Permisos::puede(Permisos::COBRAR) && DevolucionDomicilio::puedePasarAOficina($paquete)) {
            return 'Este domicilio ya está pagado. Si el cliente lo recoge aquí, toca "Lo recoge en la oficina": al entregarlo le devuelves el domicilio.';
        }

        return Permisos::puede(Permisos::COBRAR) && CobroDomicilio::puedeQuitar($paquete)
            ? 'Este paquete es a domicilio. Si el cliente vino a la oficina, primero quítale el domicilio.'
            : 'Esta entrega a domicilio la confirma quien la lleva, desde Mi ruta, o un administrador.';
    }

    /**
     * Montos del cobro al destinatario: almacenaje (calculado o editado) y domicilio.
     * Lo que ya pagó por adelantado (QR) no se vuelve a cobrar. Aparte, lo que hay que devolverle del domicilio.
     */
    public function getCobroProperty(): array
    {
        if (! $this->paquete) {
            return ['calculado' => 0.0, 'almacenaje' => 0.0, 'domicilio' => 0.0, 'total' => 0.0, 'adelantado' => 0.0, 'prepago' => false, 'devolucion' => 0.0];
        }

        $prepago = CobroDomicilio::pagado($this->paquete);
        $calculado = $this->almacenajePendiente($this->paquete);
        $almacenaje = $this->editarAlmacenaje ? $this->numero($this->almacenajeMonto) : $calculado;
        $domicilio = ($this->paquete->domicilio && ! $prepago) ? $this->numero($this->domicilioMonto) : 0.0;

        return [
            'calculado' => $calculado,
            'almacenaje' => $almacenaje,
            'domicilio' => $domicilio,
            'total' => round($almacenaje + $domicilio, 2),
            'adelantado' => round((float) $this->paquete->almacenaje_pagado, 2),
            'prepago' => $prepago,
            'devolucion' => DevolucionDomicilio::pendiente($this->paquete) ?? 0.0,
        ];
    }

    public function seleccionar(int $packageId): void
    {
        $this->paquete = $this->alcance()->find($packageId);

        if ($this->paquete) {
            $this->busqueda = $this->paquete->codigo;
        }

        $this->limpiarFormulario();
        $this->ocultarSugerencias = true;
    }

    /**
     * $texto: lo que escribió un lector USB con la ventana de "Escanear" abierta (escanear-talon.js). Llega como dato
     * y no solo en el buscador: si la cámara tenía una lectura en camino, su respuesta lo pisaría en la página antes de
     * que saliera este pedido. Con "Buscar" y con Enter no llega nada y se busca lo que dice el buscador.
     */
    public function buscar(mixed $texto = null): void
    {
        if (is_string($texto)) {
            $this->busqueda = mb_substr($texto, 0, 500);
            $this->updatedBusqueda();
        }

        // Al buscar sí queda bien escrito en el buscador: la persona ya terminó de escribir
        $this->busqueda = $this->busquedaCompleta();

        // Escrito, escaneado con la cámara o con un lector USB: el talón (REF-0457) o el número del ticket
        $leido = CodigoEscaneado::leer($this->busqueda);

        if (isset($leido['referencia'])) {
            // Adhesivo del paquete
            $this->paquete = $this->alcance()->find($leido['referencia']);
        } else {
            $this->paquete = $this->alcance()->where('codigo', $leido['codigo'] ?? strtoupper(trim($this->busqueda)))->first();
        }

        // En el buscador queda bien escrito: "REF-0457" y no "ENB-REF'0457"
        if ($leido !== null) {
            $this->busqueda = $leido['texto'];
        }

        if (! $this->paquete) {
            // De otra sucursal (V4, parte 4b; Franz eligió 2A): se dice de cuál, sin mostrar sus datos. Cada oficina
            // entrega solo lo suyo
            $deOtra = $this->deOtraSucursal($leido);

            Notification::make()
                ->title($deOtra !== null ? 'Este paquete es de la sucursal ' . $deOtra . ': se entrega allá.' : 'No se encontró ningún paquete con ese código')
                ->danger()
                ->send();
        }

        $this->limpiarFormulario();
        $this->ocultarSugerencias = true;
    }

    /**
     * El nombre de la sucursal de un paquete que esta persona no ve porque es de otra oficina; null si no existe o si no
     * es de otra. Solo para quien entrega en la oficina: al repartidor no se le dice nada de los que no son suyos.
     */
    private function deOtraSucursal(?array $leido): ?string
    {
        if (\App\Services\Sucursales::filtro() === null || ! Permisos::puede(Permisos::REGISTRAR)) {
            return null;
        }

        $todas = Package::withoutGlobalScope(Package::FILTRO_SUCURSAL)->with('sucursal:id,nombre');
        $otro = isset($leido['referencia'])
            ? $todas->find($leido['referencia'])
            : $todas->where('codigo', $leido['codigo'] ?? strtoupper(trim($this->busqueda)))->first();

        return $otro?->sucursal?->nombre;
    }

    /**
     * Lo que leyó la cámara con "Escanear" (public/js/escanear-talon.js). Si es el QR del talón o del ticket, entero
     * (CodigoEscaneado::leerQr), se busca el paquete como al escribirlo, con lo que esta persona puede abrir
     * (alcance()), y la cámara se cierra: ok true, también si no se encontró (lo dice el aviso de siempre). El celular
     * del destinatario se sigue pidiendo para entregar: el talón va pegado al paquete y no prueba quién lo retira.
     *
     * Si es otro QR (el enlace de un vendedor, el de otro negocio aunque diga "REF-…" en el medio) no se busca ni se
     * vuelve a dibujar la página: ok false y la cámara sigue mirando.
     */
    public function escaneado(mixed $texto = null): array
    {
        $leido = CodigoEscaneado::leerQr(is_string($texto) ? $texto : null);

        if ($leido === null) {
            $this->skipRender();

            return ['ok' => false];
        }

        $this->busqueda = $leido['texto'];
        $this->buscar();

        return ['ok' => true];
    }

    public function activarEdicionAlmacenaje(): void
    {
        // Cambiar lo que se cobra es de quien atiende la caja, no del repartidor
        if (! $this->paquete || ! Permisos::puede(Permisos::REGISTRAR)) {
            return;
        }

        $this->editarAlmacenaje = true;
        $this->almacenajeMonto = number_format($this->almacenajePendiente($this->paquete), 2, '.', '');
        $this->almacenajeMotivo = '';
        $this->cobroConfirmado = false;
    }

    public function cancelarEdicionAlmacenaje(): void
    {
        $this->editarAlmacenaje = false;
        $this->almacenajeMonto = '';
        $this->almacenajeMotivo = '';
        $this->cobroConfirmado = false;
    }

    /** Por qué ya no se entrega: se devolvió al remitente, se envió a otro lugar o se dio por abandonado. Null si todavía espera (o viaja). */
    private static function yaNoEspera(Package $paquete): ?string
    {
        return match ($paquete->estado) {
            'devuelto' => 'Este paquete se devolvió al remitente: ya no se entrega.',
            'enviado' => \App\Services\EnvioAOtroLugar::resumen($paquete) . ' Ya no está en la oficina.',
            'abandonado' => 'Este paquete se dio por abandonado. Si vinieron por él, un administrador lo vuelve a «Pendiente» en Editar.',
            default => null,
        };
    }

    public function confirmarEntrega(): void
    {
        if (! $this->paquete) {
            return;
        }

        // Se vuelve a leer de la base para no confiar en datos viejos de la pantalla
        $paquete = Package::find($this->paquete->id);

        if (! $paquete || $paquete->estado === 'entregado') {
            Notification::make()
                ->title('Este paquete ya fue entregado anteriormente')
                ->warning()
                ->send();

            return;
        }

        // Otra persona lo devolvió o lo dio por abandonado con esta pantalla abierta: no se entrega ni se cobra
        if (($yaNo = self::yaNoEspera($paquete)) !== null) {
            $this->error($yaNo);

            return;
        }

        // 0. Si esta persona puede entregarlo (la pantalla ya no le muestra el botón, pero se revisa igual)
        if (($motivo = $this->sinPermisoParaEntregar($paquete)) !== null) {
            $this->error($motivo);

            return;
        }

        // Cambiar el almacenaje es de quien atiende la caja: lo de otro rol no cuenta
        if ($this->editarAlmacenaje && ! Permisos::puede(Permisos::REGISTRAR)) {
            $this->cancelarEdicionAlmacenaje();
        }

        // 1. Celular del destinatario
        $ingresado = Telefono::normalizar($this->telefonoVerificacion);
        $guardado = Telefono::normalizar($paquete->destinatario_telefono);

        if ($ingresado === null || $ingresado !== $guardado) {
            $this->error('El celular no coincide con el registrado. Verifica antes de entregar.');

            return;
        }

        // 2. Quién retira
        $retiraOtro = $this->quienRetira === 'otro';

        if ($retiraOtro && (trim($this->retiraNombre) === '' || trim($this->retiraCi) === '')) {
            $this->error('Si retira otra persona, anota su nombre y su carnet');

            return;
        }

        // 3. Almacenaje (calculado, o editado con motivo). Lo pagado por adelantado ya no se cobra.
        $prepago = CobroDomicilio::pagado($paquete);
        $adelantado = round((float) $paquete->almacenaje_pagado, 2);
        $calculado = $this->almacenajePendiente($paquete);
        $almacenaje = $calculado;

        if ($this->editarAlmacenaje) {
            if (! is_numeric(str_replace(',', '.', trim($this->almacenajeMonto)))) {
                $this->error('Escribe un monto válido para el almacenaje');

                return;
            }

            $almacenaje = $this->numero($this->almacenajeMonto);
        }

        $montoModificado = abs($almacenaje - $calculado) > 0.001;

        if ($montoModificado && mb_strlen(trim($this->almacenajeMotivo)) < 3) {
            $this->error('Anota el motivo del cambio de monto del almacenaje');

            return;
        }

        // 4. Domicilio: lo lleva alguien que reparte (el administrador elige quién; el repartidor, él mismo)
        $domicilio = 0.0;
        $repartidor = null;

        if ($paquete->domicilio) {
            $repartidor = Permisos::esAdmin()
                ? Permisos::repartidores()->find((int) $this->domicilioRepartidorId)
                : auth()->user();

            if (! $repartidor) {
                $this->error('Elige quién lleva el paquete a domicilio');

                return;
            }

            // Si el domicilio ya se pagó por adelantado, aquí no se cobra. El repartidor cobra lo que fijó el personal
            // al enviar el cobro: el monto no lo cambia él
            if (! $prepago && ! Permisos::puede(Permisos::REGISTRAR)) {
                $this->domicilioMonto = number_format((float) $paquete->domicilio_monto, 2, '.', '');
            }

            if (! $prepago) {
                $monto = str_replace(',', '.', trim($this->domicilioMonto));

                if ($monto !== '' && ! is_numeric($monto)) {
                    $this->error('Escribe un monto válido para el domicilio');

                    return;
                }

                $domicilio = $this->numero($this->domicilioMonto);
            }
        }

        // 5. Cobro confirmado
        $total = round($almacenaje + $domicilio, 2);

        if ($total > 0 && ! $this->cobroConfirmado) {
            $this->error('Cobra Bs ' . number_format($total, 2) . ' y márcalo antes de entregar');

            return;
        }

        // 6. La devolución del domicilio: pagó la entrega a domicilio y prefirió recogerlo aquí
        $devolucion = DevolucionDomicilio::pendiente($paquete);

        if ($devolucion !== null) {
            if (! in_array($this->metodoDevolucion, ['efectivo', 'qr'], true)) {
                $this->error('Elige cómo le devuelves el domicilio: efectivo o transferencia');

                return;
            }

            if (! $this->devolucionConfirmada) {
                $this->error('Devuélvele Bs ' . number_format($devolucion, 2) . ' del domicilio y márcalo antes de entregar');

                return;
            }
        }

        $dias = $paquete->diasAlmacenaje();
        $periodos = $paquete->periodosAlmacenaje();
        // Solo en los domicilios: en la oficina, el lugar es siempre el mismo
        $lugar = $paquete->domicilio ? $this->lugarDeEntrega() : null;

        $resultado = DB::transaction(function () use ($paquete, $retiraOtro, $calculado, $almacenaje, $montoModificado, $domicilio, $repartidor, $total, $dias, $periodos, $prepago, $adelantado, $lugar, $devolucion): string {
            $fresco = Package::lockForUpdate()->find($paquete->id);

            if ($fresco->estado === 'entregado') {
                return 'ya_entregado';
            }

            // Cambió en este instante: viaja a otra sucursal, se devolvió o se dio por abandonado
            if ($fresco->estado !== 'pendiente') {
                return 'cambio';
            }

            // Con el paquete bloqueado: la devolución que se marcó tiene que ser la que sigue pendiente (mientras
            // tanto, otra persona pudo volverlo a domicilio o el cliente pasarlo a la oficina)
            if (DevolucionDomicilio::pendiente($fresco) !== $devolucion) {
                return 'cambio';
            }

            $nota = $montoModificado ? trim($this->almacenajeMotivo) : null;

            $datos = [
                'estado' => 'entregado',
                'entregado_por' => auth()->id(),
                'fecha_entrega' => now(),
                'retirado_por' => $retiraOtro ? trim($this->retiraNombre) : $fresco->destinatario_nombre,
                'retirado_por_ci' => $retiraOtro ? trim($this->retiraCi) : $fresco->destinatario_ci,
                'dias_almacenaje' => $dias,
                // Almacenaje total del paquete (primer período + adicionales), contando lo pagado por adelantado
                'recargo_calculado' => round($calculado + $adelantado, 2),
                'recargo_cobrado' => round($almacenaje + $adelantado, 2),
                'recargo_motivo' => $nota,
                'metodo_pago_entrega' => $total > 0 ? $this->metodoCobro : ($prepago ? 'qr' : null),
            ];

            if ($fresco->domicilio && $repartidor) {
                // El monto de un domicilio pagado por adelantado no se toca
                if (! $prepago) {
                    $datos['domicilio_monto'] = $domicilio;
                }

                $datos['domicilio_repartidor_id'] = $repartidor->id;
                $datos['domicilio_repartidor'] = $repartidor->name;
                $datos['domicilio_estado'] = 'entregado';
            }

            $fresco->update($datos);

            // Dónde estaba el celular al confirmar: queda como el lugar de la entrega (sus columnas no están en $fillable)
            if ($lugar !== null) {
                $fresco->forceFill($lugar)->save();
            }

            // Libro de caja. El almacenaje se divide en el primer período ("registro", que se
            // muestra como "Almacenaje") y los períodos adicionales ("recargo"). Un monto
            // reducido o perdonado se descuenta primero del recargo y luego del primer período.
            // Lo que ya entró a caja por adelantado no se vuelve a anotar.
            $periodo = max(1, (int) config('encarbox.periodo_dias'));
            $base = max(0.0, round((float) $fresco->costo_almacenaje - $adelantado, 2));
            $lineaBase = round(min($almacenaje, $base), 2);
            $lineaExtra = round($almacenaje - $lineaBase, 2);
            $extraCalculado = round($calculado - $base, 2);

            $referencia = [
                'package_id' => $fresco->id,
                'codigo' => $fresco->codigo,
                'lote' => $fresco->lote,
            ];

            if ($base > 0) {
                $baseModificada = abs($lineaBase - $base) > 0.001;

                Movimiento::create(array_merge($referencia, [
                    'tipo' => 'registro',
                    'monto' => $lineaBase,
                    'metodo' => $lineaBase > 0 ? $this->metodoCobro : null,
                    'concepto' => "Almacenaje (primeros {$periodo} días)",
                    'calculado' => $base,
                    'modificado' => $baseModificada,
                    'nota' => $baseModificada ? $nota : null,
                ]));
            }

            if ($extraCalculado > 0.001 || $lineaExtra > 0.001) {
                $extraModificado = abs($lineaExtra - $extraCalculado) > 0.001;
                $adicionales = max(0, $periodos - 1);

                Movimiento::create(array_merge($referencia, [
                    'tipo' => 'recargo',
                    'monto' => $lineaExtra,
                    'metodo' => $lineaExtra > 0 ? $this->metodoCobro : null,
                    'concepto' => "Recargo por almacenaje ({$adicionales} período(s) adicional(es), {$dias} días)",
                    'calculado' => $extraCalculado,
                    'modificado' => $extraModificado,
                    'nota' => $extraModificado ? $nota : null,
                ]));
            }

            if ($domicilio > 0) {
                Movimiento::create(array_merge($referencia, [
                    'tipo' => 'domicilio',
                    'monto' => $domicilio,
                    'metodo' => $this->metodoCobro,
                    // Sin pagar por adelantado: se cobró en la puerta. Con QR, se revisa después en la cuenta del QR
                    'concepto' => 'Entrega a domicilio, cobrada al entregar (lo llevó ' . $repartidor?->name . ')',
                ]));
            }

            // Lo que pagó por la entrega a domicilio sale de la caja con la entrega: si la entrega no se guarda,
            // la devolución tampoco
            if ($devolucion !== null) {
                DevolucionDomicilio::devolver($fresco, $devolucion, $this->metodoDevolucion);
            }

            return 'entregado';
        });

        if ($resultado === 'cambio') {
            $this->paquete = $this->alcance()->find($paquete->id);
            $this->limpiarFormulario();

            Notification::make()
                ->title('El paquete cambió mientras lo tenías abierto')
                ->body('Revisa lo que hay que cobrar o devolver y vuelve a confirmar.')
                ->warning()
                ->send();

            return;
        }

        if ($resultado !== 'entregado') {
            Notification::make()
                ->title('Este paquete ya fue entregado anteriormente')
                ->warning()
                ->send();

            return;
        }

        // Al vendedor que lo dejó, si activó los avisos de su página: «Entregamos su paquete…»
        AvisosVendedor::alEntregar($paquete);

        // Al cliente de un domicilio, un gracias por WhatsApp, solo si escribió en las últimas 24 horas (gratis). Nunca
        // frena la entrega
        if ($paquete->domicilio) {
            try {
                AgradecerEntrega::dispatch($paquete->id);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $montos = array_filter([
            $total > 0 ? 'Cobrado al destinatario: Bs ' . number_format($total, 2) : null,
            $devolucion !== null ? 'Devuelto del domicilio: Bs ' . number_format($devolucion, 2) : null,
        ]);

        $aviso = Notification::make()
            ->title('Paquete entregado correctamente')
            ->body($montos !== [] ? implode('. ', $montos) : null)
            ->success();

        // El comprobante de entrega ya no sale solo (20 de noviembre, a pedido de Franz, para ahorrar papel): si quien
        // retiró y pagó lo pide, está aquí, en el aviso, y buscando el paquete otra vez (la pantalla ya se limpió)
        if (! $paquete->domicilio && $total > 0 && Permisos::puede(Permisos::REGISTRAR)) {
            $aviso->duration(20000)->actions([
                NotificationAction::make('imprimirComprobante')
                    ->label('Imprimir comprobante')
                    ->icon('heroicon-o-printer')
                    ->button()
                    ->dispatch('imprimir-comprobante', ['paquete' => $paquete->id])
                    ->close(),
            ]);
        }

        $aviso->send();

        // El check verde de «salió bien» (public/js/efectos.js). Desde el mapa o Mi ruta, la pantalla vuelve allá: lo
        // muestra la página que se abre
        Exito::mostrar($this, 'Entregado', seVa: $this->volverAlMapa || $this->volverARuta);

        if ($this->volverAlMapa) {
            $this->redirect(MapaDomicilios::getUrl());

            return;
        }

        if ($this->volverARuta) {
            $this->redirect(MiRuta::getUrl(['modo' => 'mapa']));

            return;
        }

        $this->paquete = null;
        $this->busqueda = 'ENB-';
        $this->limpiarFormulario();
    }

    /**
     * El cliente vino a la oficina: el paquete deja de ser a domicilio.
     * Solo se puede si ese domicilio no está pagado y en camino.
     */
    public function quitarDomicilio(): void
    {
        // Es parte de cobrar: lo hacen caja y el administrador (App\Support\Permisos)
        if (! $this->paquete || ! Permisos::puede(Permisos::COBRAR)) {
            return;
        }

        $paquete = Package::find($this->paquete->id);

        if (! $paquete || ! CobroDomicilio::quitar($paquete)) {
            $this->error('A este paquete no se le puede quitar el domicilio');

            return;
        }

        $this->paquete = $paquete->refresh();
        $this->limpiarFormulario();

        Notification::make()
            ->title('Queda para retirar en oficina')
            ->success()
            ->send();
    }

    /**
     * El domicilio ya está pagado y el cliente lo recoge aquí (App\Services\DevolucionDomicilio): deja de ser a
     * domicilio (sale del mapa y de Mi ruta) y al entregarlo se le devuelve lo que pagó por la entrega.
     */
    public function recogeEnOficina(): void
    {
        // Como quitar el domicilio: es parte de cobrar (caja y el administrador)
        if (! $this->paquete || ! Permisos::puede(Permisos::COBRAR)) {
            return;
        }

        $paquete = Package::find($this->paquete->id);

        if (! $paquete || ! DevolucionDomicilio::pasarAOficina($paquete, 'Entregar paquete')) {
            $this->error('Este domicilio ya no se puede pasar a la oficina');

            return;
        }

        $this->paquete = $paquete;
        $this->limpiarFormulario();

        Notification::make()
            ->title('Queda para retirar en la oficina')
            ->body('Al entregarlo, devuélvele Bs ' . number_format((float) $paquete->devolucion_monto, 2) . ' del domicilio.')
            ->success()
            ->send();
    }

    /**
     * «Imprimir comprobante», en el resumen de un paquete ya entregado con cobro, si quien lo retiró lo pide.
     */
    public function reimprimirComprobante(): void
    {
        if ($this->paquete) {
            $this->imprimirComprobante($this->paquete->id);
        }
    }

    /** «Imprimir comprobante» en el aviso de «Paquete entregado» (la pantalla ya se limpió). */
    #[On('imprimir-comprobante')]
    public function imprimirComprobante(int $paquete): void
    {
        $paquete = Package::find($paquete);

        if (! $paquete || $paquete->estado !== 'entregado' || ! Permisos::puede(Permisos::REGISTRAR)) {
            return;
        }

        try {
            TicketTermico::imprimirEntrega($paquete);

            logger()->info('Comprobante de entrega impreso a pedido', [
                'usuario' => auth()->id(),
                'paquete' => $paquete->id,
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
    }

    /**
     * Almacenaje que falta cobrar: lo calculado menos lo que ya pagó por adelantado.
     * En una entrega a domicilio ya pagada no se cobra nada en la puerta.
     */
    private function almacenajePendiente(Package $paquete): float
    {
        if (CobroDomicilio::pagado($paquete) && in_array($paquete->domicilio_estado, ['programado', 'en_ruta'], true)) {
            return 0.0;
        }

        return max(0.0, round($paquete->almacenajeTotal() - (float) $paquete->almacenaje_pagado, 2));
    }

    /**
     * El lugar de la entrega a domicilio, con lo que mandó la página. null si no llegó (se confirmó desde
     * una computadora o el celular no dio la ubicación) o si no es creíble: la entrega se registra igual.
     */
    private function lugarDeEntrega(): ?array
    {
        if ($this->entregaLat === null || $this->entregaLng === null || ! UbicacionEnVivo::enBolivia($this->entregaLat, $this->entregaLng)) {
            return null;
        }

        return [
            'entrega_lat' => round($this->entregaLat, 7),
            'entrega_lng' => round($this->entregaLng, 7),
            'entrega_exactitud' => $this->entregaExactitud !== null ? min(max($this->entregaExactitud, 0), 100000) : null,
        ];
    }

    private function error(string $mensaje): void
    {
        Notification::make()
            ->title($mensaje)
            ->danger()
            ->send();
    }

    private function numero(string $valor): float
    {
        return (float) max(0, round((float) str_replace(',', '.', trim($valor)), 2));
    }

    private function limpiarFormulario(): void
    {
        $this->telefonoVerificacion = '';
        $this->quienRetira = 'destinatario';
        $this->retiraNombre = '';
        $this->retiraCi = '';
        $this->metodoCobro = 'efectivo';
        $this->cobroConfirmado = false;
        $this->editarAlmacenaje = false;
        $this->almacenajeMonto = '';
        $this->almacenajeMotivo = '';
        $this->metodoDevolucion = 'efectivo';
        $this->devolucionConfirmada = false;
        // Por defecto, quien lleva el paquete es quien tiene la sesión iniciada
        $this->domicilioRepartidorId = (string) ($this->paquete?->domicilio_repartidor_id ?? auth()->id());
        $this->domicilioMonto = ($this->paquete && $this->paquete->domicilio_monto !== null)
            ? number_format((float) $this->paquete->domicilio_monto, 2, '.', '')
            : '';
        // La ubicación es la de ahora: con otro paquete, la página la vuelve a mandar
        $this->entregaLat = null;
        $this->entregaLng = null;
        $this->entregaExactitud = null;
    }
}