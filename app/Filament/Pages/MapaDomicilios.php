<?php

namespace App\Filament\Pages;

use App\Filament\Resources\IncidenciaResource;
use App\Filament\Resources\PackageResource;
use App\Jobs\CalcularRutaCalle;
use App\Models\Package;
use App\Models\Promocion;
use App\Models\Recojo;
use App\Services\Avisos\AvisosVendedor;
use App\Services\CobroDomicilio;
use App\Services\ComprobantePago;
use App\Services\DevolucionDomicilio;
use App\Services\Promociones;
use App\Services\QrCobro;
use App\Services\Recojos;
use App\Services\RutaPorCalle;
use App\Services\TarifaDomicilio;
use App\Services\UbicacionEnVivo;
use App\Services\WhatsApp\CobroWhatsapp;
use App\Support\Domicilio;
use App\Support\EstadoDomicilio;
use App\Support\LugarDeEntrega;
use App\Support\Permisos;
use App\Support\Ruta;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Actions\Action as AccionDeAviso;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Renderless;

class MapaDomicilios extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-map-pin';

    protected static ?string $navigationGroup = 'Domicilios';

    protected static ?string $navigationLabel = 'Mapa de domicilios';

    protected static ?string $title = 'Mapa de domicilios';

    protected static ?string $slug = 'mapa-domicilios';

    protected static ?int $navigationSort = 0;

    protected static string $view = 'filament.pages.mapa-domicilios';

    /** Los domicilios de todos: es de quien cobra y asigna (Permisos). Mi ruta, que hereda de aquí, tiene su propia regla. */
    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::VER_DOMICILIOS);
    }

    /**
     * En el menú, al lado de "Mapa de domicilios": cuántos cobros llevan 23 horas o más sin pago
     * o ya vencieron. Así se ve desde cualquier pantalla, sin tener el mapa abierto.
     */
    public static function getNavigationBadge(): ?string
    {
        $cantidad = CobroDomicilio::cuantosEnAlerta();

        return $cantidad > 0 ? (string) $cantidad : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Cobros que llevan ' . CobroDomicilio::HORAS_PARA_AVISAR . ' horas o más sin pago';
    }

    protected const ZONA_HORARIA = 'America/La_Paz';

    /** Página a la que vuelve la entrega: "mapa" aquí, "ruta" en Mi ruta. */
    protected const DESDE = 'mapa';

    protected function getViewData(): array
    {
        // Quienes pueden llevar un domicilio: administradores y repartidores (caja no reparte)
        $activos = Permisos::repartidores()->pluck('name', 'id');

        return [
            // Para el filtro: los demás (el propio aparece como "Mis entregas")
            'repartidores' => $activos->except(auth()->id()),
            'config' => [
                'datos' => asset('mapa/cochabamba.json'),
                'oficina' => config('encarbox.oficina'),
                // Los del domicilio y los de los recojos de los vendedores (App\Services\Recojos)
                'estados' => array_merge(EstadoDomicilio::paraMapa(), Recojos::paraMapa()),
                // La tarifa por tramos, para los anillos de referencia y para estimar recorridos
                'zonas' => TarifaDomicilio::paraMapa(),
                // Para asignar: los que pueden repartir
                'repartidores' => $activos->map(fn ($nombre, $id) => ['id' => (int) $id, 'nombre' => $nombre])->values()->all(),
                // La lista de entregas en PDF, para imprimir y hacer firmar. La página le agrega el día y el repartidor
                'lista' => route('filament.admin.domicilios.lista-entregas'),
                // La misma lista en Excel, para revisar o archivar: solo quien ve los domicilios de todos (no en Mi ruta)
                'lista_excel' => Permisos::puede(Permisos::VER_DOMICILIOS) ? route('filament.admin.domicilios.lista-entregas-excel') : null,
                // Desde cuántas horas sin pago se avisa que un cobro está por vencer
                'horas_aviso' => CobroDomicilio::HORAS_PARA_AVISAR,
                // Ubicación en vivo de quien está en ruta: cada cuánto la manda Mi ruta, desde cuándo se ve
                // "sin señal" y si esta persona puede ver a los demás en el mapa (solo el administrador)
                'vivo' => UbicacionEnVivo::config() + ['ver' => (bool) auth()->user()?->hasRole('admin')],
            ],
        ];
    }

    /**
     * Domicilios de un día. Lo entregado se ve el día en que se entregó. Lo pendiente, el día
     * que tiene programado; hoy se suma todo lo que quedó de días anteriores y lo que falta
     * resolver (por cobrar, esperando pago, vencido, no estaba), para que nada se pierda de vista.
     * Los que hay que entregar y tienen ubicación llevan su número de parada en la ruta sugerida.
     */
    #[Renderless]
    public function cargar(string $fecha, ?string $repartidor = null): array
    {
        // Quien no ve los domicilios de todos (el repartidor, desde Mi ruta) ve solo los suyos, pida lo que pida
        if (! Permisos::puede(Permisos::VER_DOMICILIOS)) {
            $repartidor = (string) auth()->id();
        }

        $fecha = $this->fechaValida($fecha);
        $hoy = now(self::ZONA_HORARIA)->toDateString();

        CobroDomicilio::vencer();

        // Un QR vencido no se le manda al cliente
        $qr = QrCobro::vencido() ? null : QrCobro::url();

        $paquetes = Package::query()
            ->with('repartidor:id,name')
            ->where('domicilio', true)
            ->where(function (Builder $q) use ($fecha, $hoy) {
                $q->where(fn (Builder $q) => $q->where('estado', 'entregado')->whereDate('fecha_entrega', $fecha))
                    ->orWhere(function (Builder $q) use ($fecha, $hoy) {
                        $q->where('estado', '!=', 'entregado')->where(function (Builder $q) use ($fecha, $hoy) {
                            $q->whereDate('domicilio_fecha', $fecha);

                            if ($fecha >= $hoy) {
                                $q->orWhereNull('domicilio_fecha');
                            }

                            if ($fecha === $hoy) {
                                $q->orWhereDate('domicilio_fecha', '<', $hoy)
                                    ->orWhereNull('domicilio_estado')
                                    ->orWhereNotIn('domicilio_estado', EstadoDomicilio::EN_RUTA);
                            }
                        });
                    });
            })
            ->when($repartidor === 'sin', fn (Builder $q) => $q->whereNull('domicilio_repartidor_id'))
            ->when(ctype_digit((string) $repartidor), fn (Builder $q) => $q->where('domicilio_repartidor_id', (int) $repartidor))
            ->limit(300)
            ->get();

        // Cómo van los cobros enviados por WhatsApp (si llegaron, si se leyeron), en una sola consulta
        $envios = CobroWhatsapp::estados($paquetes);

        $paquetes = $paquetes->map(fn (Package $p) => $this->datosPaquete($p, $qr, $envios));

        // Los recojos de los vendedores de ese día (App\Services\Recojos), con el mismo filtro de repartidor: van
        // en la misma ruta que las entregas, ordenados por cercanía
        $paquetes = $paquetes
            ->concat(Recojos::delDia($fecha, $repartidor)->map(fn (Recojo $r) => Recojos::paraParada($r)))
            ->values();

        $paradas = $paquetes
            ->filter(fn (array $p) => (in_array($p['estado'], EstadoDomicilio::EN_RUTA, true) || $p['estado'] === 'recojo') && $p['lat'] !== null)
            ->map(fn (array $p) => [$p['lat'], $p['lng']])
            ->all();
        $oficina = config('encarbox.oficina');
        $posicion = array_flip(Ruta::ordenar($paradas, $oficina['lat'], $oficina['lng']));

        return $paquetes
            ->map(fn (array $p, $clave) => $p + ['parada' => isset($posicion[$clave]) ? $posicion[$clave] + 1 : null])
            ->sortBy([
                fn (array $a, array $b) => ($a['parada'] ?? PHP_INT_MAX) <=> ($b['parada'] ?? PHP_INT_MAX),
                ['orden', 'asc'],
                ['km', 'asc'],
            ])
            ->values()
            ->all();
    }

    /**
     * Dónde está cada persona que tiene paquetes en ruta, con el mismo filtro de repartidor que el
     * mapa. Solo para el administrador: a los demás no se les dice dónde andan sus compañeros.
     * La página la pide junto con cargar(), y solo mirando hoy.
     */
    #[Renderless]
    public function repartidoresEnRuta(?string $repartidor = null): array
    {
        if (! auth()->user()?->hasRole('admin')) {
            return [];
        }

        return UbicacionEnVivo::repartidores($repartidor);
    }

    /**
     * "Recogido": los paquetes de un vendedor (App\Services\Recojos). Lo marca quien va, si reparte, y el
     * administrador; caja no reparte.
     */
    #[Renderless]
    public function recogido(int $id): bool
    {
        $recojo = Recojo::query()->with('vendedor')->find($id);

        if (! $recojo || ! Recojos::puedeRecoger($recojo)) {
            return $this->sinPermiso();
        }

        if (! Recojos::recoger($recojo, auth()->user())) {
            Notification::make()->title('Ese recojo ya no estaba pendiente')->warning()->send();

            return false;
        }

        Notification::make()->title('Recogido: ' . $recojo->vendedor->nombre)->success()->send();

        return true;
    }

    /** La ubicación de un vendedor, marcada en el mapa con su recojo: queda para los siguientes. */
    #[Renderless]
    public function ubicarRecojo(int $id, float $lat, float $lng): bool
    {
        // Como en Vendedores: es de quien registra (administradores y caja)
        if (! Permisos::puede(Permisos::REGISTRAR)) {
            return $this->sinPermiso();
        }

        $recojo = Recojo::query()->with('vendedor')->find($id);

        if (! $recojo || ! Recojos::enCochabamba($lat, $lng)) {
            Notification::make()->title('No se pudo guardar la ubicación')->danger()->send();

            return false;
        }

        Recojos::guardarUbicacion($recojo->vendedor, ['lat' => round($lat, 7), 'lng' => round($lng, 7)]);

        Notification::make()
            ->title('Ubicación guardada')
            ->body('Queda para los siguientes recojos de ' . $recojo->vendedor->nombre . '.')
            ->success()
            ->send();

        return true;
    }

    /** Quién va a un recojo, desde la ficha del mapa. Como al programarlo: a alguien que puede repartir. */
    #[Renderless]
    public function asignarRecojo(int $id, ?int $repartidorId = null): bool
    {
        if (! Permisos::puede(Permisos::REGISTRAR)) {
            return $this->sinPermiso();
        }

        $recojo = Recojo::query()->where('estado', 'pendiente')->find($id);
        $repartidor = $repartidorId !== null ? Permisos::repartidores()->find($repartidorId) : null;

        if (! $recojo || ($repartidorId !== null && ! $repartidor)) {
            Notification::make()->title('No se pudo asignar')->danger()->send();

            return false;
        }

        $recojo->update(['repartidor_id' => $repartidor?->getKey()]);

        Notification::make()
            ->title($repartidor ? 'Recojo asignado a ' . $repartidor->name : 'Recojo sin repartidor')
            ->success()
            ->send();

        return true;
    }

    /** Guarda la ubicación que se marcó en el mapa para un domicilio. */
    #[Renderless]
    public function ubicar(int $id, float $lat, float $lng): bool
    {
        // Corregir la ubicación es parte de cobrar: de ella sale el precio
        if (! Permisos::puede(Permisos::COBRAR)) {
            return $this->sinPermiso();
        }

        $enCochabamba = $lat > -18.0 && $lat < -16.9 && $lng > -66.7 && $lng < -65.6;
        $paquete = Package::query()->where('domicilio', true)->find($id);

        if (! $enCochabamba || ! $paquete) {
            Notification::make()->title('No se pudo guardar la ubicación')->danger()->send();

            return false;
        }

        $paquete->update([
            'domicilio_lat' => round($lat, 7),
            'domicilio_lng' => round($lng, 7),
        ]);

        // La distancia por calle hasta ahí, para el precio: la cola la calcula mientras tanto
        if (RutaPorCalle::activa()) {
            CalcularRutaCalle::dispatch(round($lat, 7), round($lng, 7));
        }

        Notification::make()
            ->title('Ubicación guardada')
            ->body($paquete->codigo . ' · ' . $paquete->destinatario_nombre)
            ->success()
            ->send();

        return true;
    }

    /** El cliente no estaba: no hay segundo intento, el paquete vuelve a la oficina. */
    #[Renderless]
    public function noEstaba(int $id): bool
    {
        $paquete = Package::query()
            ->where('domicilio', true)
            ->where('estado', '!=', 'entregado')
            ->find($id);

        if (! $paquete) {
            Notification::make()->title('Ese paquete ya no está pendiente')->warning()->send();

            return false;
        }

        // Lo marca quien reparte: el repartidor, solo en sus paquetes en camino
        if (! Permisos::puedeRepartir($paquete)) {
            return $this->sinPermiso();
        }

        // Cuándo y quién, para el reporte de domicilios (App\Services\ReporteDomicilios). Si vuelve a salir y
        // otra vez no está, queda la última vez
        $paquete->forceFill([
            'domicilio_estado' => 'no_estaba',
            'domicilio_no_estaba_at' => now(),
            'domicilio_no_estaba_por' => auth()->id(),
        ])->save();

        logger()->info('Domicilio: el cliente no estaba', ['paquete' => $paquete->id, 'usuario' => auth()->id()]);

        // Al vendedor que lo dejó, si activó los avisos de su página, para que pueda avisarle a su cliente
        AvisosVendedor::alNoEstar($paquete);

        // Vuelve a su casillero: su lugar lo esperó mientras iba en ruta (casilleros, 19 de noviembre)
        $casillero = \App\Services\Casilleros::normalizar($paquete->ubicacion);

        Notification::make()
            ->title('Marcado: no estaba')
            ->body($casillero !== null
                ? "{$paquete->codigo} vuelve a la oficina: guárdalo en {$casillero}."
                : $paquete->codigo . ' vuelve a la oficina.')
            ->warning()
            ->send();

        return true;
    }

    /** Asigna un repartidor a un domicilio pendiente, o se lo quita si llega vacío. */
    #[Renderless]
    public function asignar(int $id, ?int $repartidorId = null): bool
    {
        $paquete = Package::query()
            ->where('domicilio', true)
            ->where('estado', '!=', 'entregado')
            ->find($id);

        if (! $paquete) {
            Notification::make()->title('Ese paquete ya no está pendiente')->warning()->send();

            return false;
        }

        // Caja asigna solo con el pago comprobado; el administrador, siempre
        if (! Permisos::puedeAsignar($paquete)) {
            return $this->sinPermiso('Caja asigna el repartidor después de confirmar el pago');
        }

        $repartidor = $repartidorId ? Permisos::repartidores()->find($repartidorId) : null;

        if ($repartidorId && ! $repartidor) {
            Notification::make()->title('Esa persona no puede repartir')->body('Tiene que ser una cuenta activa de administrador o de repartidor.')->danger()->send();

            return false;
        }

        // Ya lo tenía esa persona (o ya estaba sin repartidor): no hay nada que cambiar
        if ((int) $paquete->domicilio_repartidor_id === (int) $repartidor?->id) {
            return true;
        }

        $datos = [
            'domicilio_repartidor_id' => $repartidor?->id,
            'domicilio_repartidor' => $repartidor?->name,
        ];

        // Si el repartidor anterior ya había salido a ruta, el nuevo todavía no salió
        if ($paquete->domicilio_estado === 'en_ruta') {
            $datos['domicilio_estado'] = 'programado';
        }

        $paquete->update($datos);

        Notification::make()
            ->title($repartidor ? 'Asignado a ' . $repartidor->name : 'Quedó sin repartidor')
            ->body($paquete->codigo . ' · ' . $paquete->destinatario_nombre)
            ->success()
            ->send();

        return true;
    }

    /** Asigna un repartidor a varios domicilios por entregar que todavía no tienen. */
    #[Renderless]
    public function asignarVarios(array $ids, int $repartidorId): int
    {
        // Solo toca paquetes por entregar, que ya están pagados: caja también puede
        if (! Permisos::puede(Permisos::ASIGNAR)) {
            $this->sinPermiso();

            return 0;
        }

        $repartidor = Permisos::repartidores()->find($repartidorId);
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, 300);

        if (! $repartidor || $ids === []) {
            Notification::make()->title('No se pudo asignar')->danger()->send();

            return 0;
        }

        $cantidad = Package::query()
            ->whereKey($ids)
            ->where('domicilio', true)
            ->where('estado', '!=', 'entregado')
            ->whereNull('domicilio_repartidor_id')
            ->where('domicilio_estado', 'programado')
            ->update([
                'domicilio_repartidor_id' => $repartidor->id,
                'domicilio_repartidor' => $repartidor->name,
            ]);

        Notification::make()
            ->title($cantidad === 1 ? '1 paquete asignado a ' . $repartidor->name : "{$cantidad} paquetes asignados a {$repartidor->name}")
            ->success()
            ->send();

        return $cantidad;
    }

    /** Ventana "Cobrar": fija el monto del domicilio y abre el plazo de 24 horas para pagar. */
    public function cobrarAction(): Action
    {
        return Action::make('cobrar')
            ->modalHeading('Cobrar domicilio')
            ->modalDescription(fn (array $arguments): ?string => $this->tituloPaquete($arguments))
            ->modalSubmitActionLabel('Cobrar')
            ->modalWidth(MaxWidth::Medium)
            ->visible(fn (): bool => Permisos::puede(Permisos::COBRAR))
            ->mountUsing(function (Form $form, array $arguments, Action $action): void {
                if (! Permisos::puede(Permisos::COBRAR)) {
                    $this->sinPermiso();
                    $action->cancel();
                }

                $paquete = $this->paqueteDomicilio($arguments);

                if (! $paquete || ! CobroDomicilio::puedeCobrar($paquete)) {
                    Notification::make()->title('Ese paquete ya no se puede cobrar')->warning()->send();
                    $action->cancel();
                }

                // El precio sugerido sale de la distancia por calle: si todavía no está calculada, se pide ahora
                $sugerencia = $paquete->domicilio_lat !== null && $paquete->domicilio_lng !== null
                    ? TarifaDomicilio::sugerir((float) $paquete->domicilio_lat, (float) $paquete->domicilio_lng, true)
                    : null;
                $sugerido = $sugerencia['precio'] ?? null;

                // Con una promoción encendida (App\Services\Promociones), el precio sugerido viene con el descuento.
                // Un cobro que ya tenía monto (Cambiar monto, Volver a cobrar) lo conserva, y la casilla queda como
                // se cobró la vez anterior
                $promocion = $sugerido !== null ? Promociones::activa() : null;
                $conPromocion = $promocion !== null ? Promociones::precio($promocion, (float) $sugerido) : null;
                $usaPromocion = $promocion !== null
                    && ($paquete->domicilio_monto === null || (int) $paquete->domicilio_promocion_id === (int) $promocion->getKey());
                $monto = $paquete->domicilio_monto ?? ($usaPromocion ? $conPromocion : $sugerido);

                $form->fill([
                    'paquete' => $paquete->id,
                    'domicilio' => $monto !== null ? (string) (float) $monto : null,
                    'sugerido_texto' => self::textoSugerido($sugerencia),
                    'promocion' => $promocion?->getKey(),
                    'promocion_texto' => $promocion !== null
                        ? 'Con la promoción «' . $promocion->nombre . '» (' . Promociones::descuento($promocion) . '): '
                            . CobroDomicilio::bs((float) $conPromocion) . ' en vez de ' . CobroDomicilio::bs((float) $sugerido) . '.'
                        : null,
                    'precio_normal' => $sugerido,
                    'precio_promocion' => $conPromocion,
                    'con_promocion' => $usaPromocion,
                ]);
            })
            ->form([
                Hidden::make('paquete'),
                Hidden::make('sugerido_texto'),
                Hidden::make('promocion'),
                Hidden::make('promocion_texto'),
                Hidden::make('precio_normal'),
                Hidden::make('precio_promocion'),
                // Encendida, la promoción se aplica sola; sin la casilla, vuelve el precio de siempre
                Checkbox::make('con_promocion')
                    ->label('Aplicar la promoción')
                    ->helperText(fn (Get $get): ?string => $get('promocion_texto'))
                    ->visible(fn (Get $get): bool => filled($get('promocion')))
                    ->live()
                    ->afterStateUpdated(function (?bool $state, Get $get, Set $set): void {
                        $precio = $state ? $get('precio_promocion') : $get('precio_normal');

                        if (is_numeric($precio)) {
                            $set('domicilio', (string) (float) $precio);
                        }
                    }),
                TextInput::make('domicilio')
                    ->label('Monto del domicilio')
                    ->prefix('Bs')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(999)
                    ->required()
                    ->live(debounce: 400)
                    ->helperText(fn (Get $get): ?string => $get('sugerido_texto')),
                Placeholder::make('total')
                    ->label('Total que paga el cliente')
                    ->content(function (Get $get): string {
                        $paquete = Package::find((int) $get('paquete'));

                        if (! $paquete) {
                            return '—';
                        }

                        $cobro = CobroDomicilio::calcular($paquete, (float) $get('domicilio'));

                        if ($cobro['total'] <= 0) {
                            return 'Bs 0. No hay nada que pagar.';
                        }

                        return CobroDomicilio::bs($cobro['total'])
                            . ($cobro['almacenaje'] > 0 ? ' (incluye ' . CobroDomicilio::bs($cobro['almacenaje']) . ' de almacenaje)' : '')
                            // Al cliente ya no se le dice el plazo: quien cobra tiene que saber que el aviso le llega a él
                            . '. Al cliente le llega solo el total, sin fecha límite. Si pasan '
                            . CobroDomicilio::HORAS_PARA_AVISAR . ' horas sin pago, el sistema te avisa; a las '
                            . CobroDomicilio::HORAS_PARA_PAGAR . ' queda vencido.';
                    }),
                Placeholder::make('envio')
                    ->label('Envío al cliente')
                    ->visible(fn (): bool => CobroWhatsapp::activo())
                    ->content(function (Get $get): string {
                        $paquete = Package::find((int) $get('paquete'));

                        if (! $paquete) {
                            return '—';
                        }

                        if (CobroDomicilio::calcular($paquete, (float) $get('domicilio'))['total'] <= 0) {
                            return 'No hace falta: el paquete queda listo para entregar.';
                        }

                        $motivo = CobroWhatsapp::impedimento($paquete);

                        return $motivo === null
                            ? 'Al cobrar, el sistema le envía el QR y el monto por WhatsApp.'
                            : 'No se va a enviar solo: ' . lcfirst($motivo) . ' Tendrás que enviárselo a mano.';
                    }),
            ])
            ->action(function (array $data): void {
                abort_unless(Permisos::puede(Permisos::COBRAR), 403);

                $paquete = $this->paqueteDomicilio($data);
                // La promoción que mostraba la ventana, si la casilla quedó marcada: se cobró con ella aunque alguien
                // la haya apagado mientras tanto (el precio es el que se escribió). Una que ya no existe no se anota
                $promocion = ($data['con_promocion'] ?? false) && filled($data['promocion'] ?? null)
                    ? Promocion::query()->whereKey((int) $data['promocion'])->value('id')
                    : null;
                $cobro = $paquete ? CobroDomicilio::cobrar($paquete, (float) $data['domicilio'], $promocion !== null ? (int) $promocion : null) : null;

                if (! $cobro) {
                    Notification::make()->title('Ese paquete ya no se puede cobrar')->warning()->send();
                } elseif ($cobro['total'] <= 0) {
                    // No hay nada que pagar: queda listo para entregar
                    CobroDomicilio::confirmarPago($paquete, Domicilio::siguienteDiaHabil());
                    Notification::make()->title('Sin costo: quedó por entregar')->body($paquete->codigo)->success()->send();
                } else {
                    // Se le envía al cliente el QR con el monto; si no se puede, el aviso dice por qué
                    $envio = app(CobroWhatsapp::class)->enviar($paquete);

                    $this->avisarCobro($paquete, CobroDomicilio::bs($cobro['total']), $envio);
                }

                $this->dispatch('domicilios-cambio');
            });
    }

    /** Avisa cómo quedó un cobro recién hecho: enviado por WhatsApp, o pendiente de enviarlo a mano. */
    private function avisarCobro(Package $paquete, string $total, array $envio): void
    {
        if ($envio['enviado']) {
            Notification::make()
                ->title("Cobro de {$total} enviado por WhatsApp")
                ->body($paquete->codigo . ' queda esperando el pago.')
                ->success()
                ->send();
        } elseif ($envio['motivo'] === null) {
            // Sin envío automático: lo envía el personal
            Notification::make()
                ->title("Cobro de {$total} registrado")
                ->body($paquete->codigo . ' queda esperando el pago. Envíale el QR y el monto al cliente.')
                ->success()
                ->send();
        } else {
            Notification::make()
                ->title("Cobro de {$total} registrado, pero no se envió")
                ->body($envio['motivo'] . ' Envíaselo a mano desde la ficha del paquete.')
                ->warning()
                ->persistent()
                ->send();
        }
    }

    /** Envía (o reenvía) por WhatsApp el cobro de un paquete que espera el pago. */
    #[Renderless]
    public function enviarCobro(int $id): bool
    {
        if (! Permisos::puede(Permisos::COBRAR)) {
            return $this->sinPermiso();
        }

        $paquete = $this->paqueteDomicilio(['paquete' => $id]);

        if (! $paquete || EstadoDomicilio::de($paquete) !== 'esperando_pago') {
            Notification::make()->title('Ese paquete no está esperando un pago')->warning()->send();

            return false;
        }

        // Un doble toque no manda dos mensajes seguidos
        $reciente = filled($paquete->domicilio_cobro_wamid)
            && $paquete->domicilio_cobro_enviado_at !== null
            && Carbon::parse($paquete->domicilio_cobro_enviado_at)->gt(now()->subMinute());

        if ($reciente) {
            Notification::make()->title('El cobro se acaba de enviar')->body('Espera un minuto para reenviarlo.')->warning()->send();

            return false;
        }

        $envio = app(CobroWhatsapp::class)->enviar($paquete);

        if ($envio['enviado']) {
            Notification::make()->title('Cobro enviado por WhatsApp')->body($paquete->codigo . ' · ' . $paquete->destinatario_nombre)->success()->send();
        } else {
            Notification::make()
                ->title('No se pudo enviar el cobro')
                ->body(($envio['motivo'] ?? 'El envío automático por WhatsApp está apagado.') . ' Envíaselo a mano.')
                ->warning()
                ->send();
        }

        return $envio['enviado'];
    }

    /** El personal abrió WhatsApp para enviar el cobro a mano: queda anotado como enviado. */
    #[Renderless]
    public function cobroEnviadoAMano(int $id): bool
    {
        if (! Permisos::puede(Permisos::COBRAR)) {
            return false;
        }

        $paquete = $this->paqueteDomicilio(['paquete' => $id]);

        if (! $paquete) {
            return false;
        }

        // Si el sistema ya lo envió y el mensaje no falló, eso es lo que queda anotado
        $wamid = $paquete->domicilio_cobro_wamid;

        if (filled($wamid) && (CobroWhatsapp::estados([$paquete])[$wamid] ?? null) !== 'failed') {
            return true;
        }

        return CobroDomicilio::registrarEnvio($paquete);
    }

    /**
     * Ventana "Confirmar pago": entra al libro de caja como QR y el paquete queda por entregar.
     * Aquí se decide el día de entrega, que es el que se le avisa al cliente: lo normal es el
     * siguiente día hábil, pero puede ser hoy mismo u otra fecha.
     */
    public function confirmarPagoAction(): Action
    {
        return Action::make('confirmarPago')
            ->modalHeading('Confirmar pago')
            ->modalDescription(fn (array $arguments): ?string => $this->tituloPaquete($arguments))
            ->modalSubmitActionLabel('Confirmar pago')
            // Un poco más ancha que la de cobrar: las tres opciones de día entran en una sola línea
            ->modalWidth(MaxWidth::Large)
            // En el celular va más apretada, para llegar a "Confirmar pago" sin deslizar (css/mapa-domicilios.css)
            ->extraModalWindowAttributes(['class' => 'me-dom-ventana-pago'])
            ->color('success')
            ->visible(fn (): bool => Permisos::puede(Permisos::COBRAR))
            ->mountUsing(function (Form $form, array $arguments, Action $action): void {
                if (! Permisos::puede(Permisos::COBRAR)) {
                    $this->sinPermiso();
                    $action->cancel();
                }

                $paquete = $this->paqueteDomicilio($arguments);

                if (! $paquete || ! CobroDomicilio::puedeConfirmar($paquete)) {
                    Notification::make()->title('Ese paquete no está esperando un pago')->warning()->send();
                    $action->cancel();
                }

                $form->fill([
                    'paquete' => $paquete->id,
                    'dia' => 'habil',
                    // Por si elige "Otra fecha": empieza en el siguiente día hábil
                    'fecha' => Domicilio::siguienteDiaHabil()->toDateString(),
                ]);
            })
            ->form([
                Hidden::make('paquete'),
                Placeholder::make('monto')
                    ->label('Monto que tiene que haber llegado por QR')
                    ->content(function (Get $get): string {
                        $paquete = Package::find((int) $get('paquete'));

                        return $paquete ? CobroDomicilio::detalle($paquete) . '. Revisa el banco antes de confirmar.' : '—';
                    }),
                Placeholder::make('comprobante')
                    ->label('Comprobante que envió el cliente')
                    ->visible(fn (Get $get): bool => ($p = Package::find((int) $get('paquete'))) !== null && ComprobantePago::tiene($p))
                    ->content(fn (Get $get): HtmlString => $this->vistaComprobante(Package::find((int) $get('paquete')))),
                TextInput::make('referencia')
                    ->label('Comprobante o nombre de quien pagó')
                    ->placeholder('Opcional')
                    ->maxLength(120),
                ToggleButtons::make('dia')
                    ->label('Día de entrega')
                    ->options(fn (): array => $this->diasDeEntrega())
                    ->inline()
                    ->required()
                    ->live()
                    ->helperText('Es el día que se le avisa al cliente.'),
                DatePicker::make('fecha')
                    ->label('Fecha de entrega')
                    ->visible(fn (Get $get): bool => $get('dia') === 'otra')
                    ->required(fn (Get $get): bool => $get('dia') === 'otra')
                    ->minDate(fn () => now(self::ZONA_HORARIA)->startOfDay()),
            ])
            ->action(function (array $data): void {
                abort_unless(Permisos::puede(Permisos::COBRAR), 403);

                $paquete = $this->paqueteDomicilio($data);
                $entrega = match ($data['dia'] ?? 'habil') {
                    'hoy' => now(self::ZONA_HORARIA)->startOfDay(),
                    'otra' => Carbon::parse($data['fecha'], self::ZONA_HORARIA)->startOfDay(),
                    default => Domicilio::siguienteDiaHabil(),
                };

                if ($paquete && CobroDomicilio::confirmarPago($paquete, $entrega, $data['referencia'] ?? null)) {
                    $this->avisarPagoConfirmado($paquete->refresh(), $entrega);
                } else {
                    Notification::make()->title('Ese paquete no está esperando un pago')->warning()->send();
                }

                $this->dispatch('domicilios-cambio');
            });
    }

    /**
     * Los días que se ofrecen al confirmar un pago, con la fecha a la vista para no equivocarse:
     * "Mañana, sábado 14" (o "Lunes 16" cuando mañana no se entrega), "Hoy, viernes 13" y "Otra fecha".
     */
    private function diasDeEntrega(): array
    {
        $hoy = now(self::ZONA_HORARIA)->startOfDay();
        $habil = Domicilio::siguienteDiaHabil();
        $dia = fn (Carbon $fecha): string => $fecha->locale('es')->isoFormat('dddd D');

        return [
            'habil' => $habil->toDateString() === $hoy->copy()->addDay()->toDateString()
                ? 'Mañana, ' . $dia($habil)
                : ucfirst($dia($habil)),
            'hoy' => 'Hoy, ' . $dia($hoy),
            'otra' => 'Otra fecha',
        ];
    }

    /** Con el pago confirmado, se le avisa al cliente por WhatsApp qué día se entrega. */
    private function avisarPagoConfirmado(Package $paquete, Carbon $entrega): void
    {
        $aviso = app(CobroWhatsapp::class)->avisarPago($paquete);
        $resumen = $paquete->codigo . ' se entrega el ' . Domicilio::fechaLegible($entrega) . '.';

        if ($aviso['enviado']) {
            Notification::make()->title('Pago confirmado')->body($resumen . ' Se le avisó al cliente por WhatsApp.')->success()->send();

            return;
        }

        if ($aviso['motivo'] === null) {
            // Sin envío automático: como siempre
            Notification::make()->title('Pago confirmado')->body($resumen)->success()->send();

            return;
        }

        $digitos = preg_replace('/\D+/', '', (string) $paquete->destinatario_telefono);
        $digitos = strlen($digitos) === 8 ? '591' . $digitos : $digitos;

        Notification::make()
            ->title('Pago confirmado, pero no se le avisó al cliente')
            ->body($resumen . ' ' . $aviso['motivo'])
            ->warning()
            ->persistent()
            ->actions($digitos === '' ? [] : [
                AccionDeAviso::make('avisar')
                    ->label('Avisarle a mano')
                    ->button()
                    ->url('https://wa.me/' . $digitos . '?text=' . rawurlencode(CobroDomicilio::mensajePagoConfirmado($paquete)), shouldOpenInNewTab: true),
            ])
            ->send();
    }

    /** El comprobante dentro de la ventana: la imagen (o un enlace si es PDF) y a qué hora llegó. */
    private function vistaComprobante(?Package $paquete): HtmlString
    {
        $url = $paquete ? ComprobantePago::url($paquete) : null;

        if ($url === null) {
            return new HtmlString('—');
        }

        $pie = e(ComprobantePago::texto($paquete));
        $url = e($url);

        return new HtmlString(
            ComprobantePago::esImagen($paquete)
                // En una caja: en el celular, el pie va al lado de la foto (una captura es alta y angosta) y no debajo
                ? "<div class=\"me-dom-vista-caja\"><a href=\"{$url}\" target=\"_blank\" rel=\"noopener\" class=\"me-dom-vista\"><img src=\"{$url}\" alt=\"Comprobante de pago\"></a><span class=\"me-dom-vista-pie\">{$pie} Tócalo para verlo en grande.</span></div>"
                : "<a href=\"{$url}\" target=\"_blank\" rel=\"noopener\" class=\"me-dom-vista-enlace\">Abrir el comprobante</a><span class=\"me-dom-vista-pie\">{$pie}</span>"
        );
    }

    /** Quita el domicilio: el paquete queda para retirar en la oficina. */
    public function quitarDomicilioAction(): Action
    {
        return Action::make('quitarDomicilio')
            ->requiresConfirmation()
            ->modalHeading('Quitar el domicilio')
            ->modalDescription(fn (array $arguments): string => collect([$this->tituloPaquete($arguments), 'El paquete queda para retirar en la oficina.'])->filter()->implode('. '))
            ->modalSubmitActionLabel('Quitar domicilio')
            ->color('danger')
            ->visible(fn (): bool => Permisos::puede(Permisos::COBRAR))
            ->action(function (array $arguments): void {
                abort_unless(Permisos::puede(Permisos::COBRAR), 403);

                $paquete = $this->paqueteDomicilio($arguments);

                if ($paquete && CobroDomicilio::quitar($paquete)) {
                    Notification::make()->title('Queda para retirar en oficina')->body($paquete->codigo)->success()->send();
                } else {
                    Notification::make()->title('A ese paquete no se le puede quitar el domicilio')->warning()->send();
                }

                $this->dispatch('domicilios-cambio');
            });
    }

    /**
     * Ventana "Anotar incidencia": un problema con el paquete (App\Services\Incidencias), con los mismos campos que en
     * Paquetes. Desde la ficha del mapa y, en Mi ruta, desde la parada: el repartidor, solo en sus paquetes
     * (Permisos::puedeAnotarIncidencia). Vale también para un paquete ya entregado.
     */
    public function anotarIncidenciaAction(): Action
    {
        return Action::make('anotarIncidencia')
            ->modalHeading('Anotar incidencia')
            ->modalDescription(fn (array $arguments): ?string => ($p = $this->paqueteIncidencia($arguments)) ? $p->codigo . ' · ' . $p->destinatario_nombre : null)
            ->modalSubmitActionLabel('Anotar incidencia')
            ->modalWidth(MaxWidth::ExtraLarge)
            ->visible(fn (): bool => Permisos::puede(Permisos::ANOTAR_INCIDENCIAS))
            ->mountUsing(function (Form $form, array $arguments, Action $action): void {
                if ($this->paqueteIncidencia($arguments) === null) {
                    // O no existe, o no es suyo (el repartidor, solo en sus paquetes)
                    Package::query()->whereKey((int) ($arguments['paquete'] ?? 0))->exists()
                        ? $this->sinPermiso()
                        : Notification::make()->title('Ese paquete ya no está')->warning()->send();
                    $action->cancel();
                }

                $form->fill();
            })
            ->form(IncidenciaResource::campos())
            ->action(function (array $data, array $arguments, Action $action): void {
                // Otra vez: el paquete de la ventana se puede cambiar con la ventana ya abierta, armando el pedido a mano
                $paquete = $this->paqueteIncidencia($arguments);

                abort_if($paquete === null, 403);

                // Si no se pudo (el aviso dice por qué), la ventana queda abierta con lo escrito
                if (IncidenciaResource::anotarDesdeFormulario($paquete, $data) === null) {
                    $action->halt();
                }
            });
    }

    /**
     * El paquete de la ventana "Anotar incidencia" (por "paquete" => id), entregado o no, solo si esta persona le puede
     * anotar una: así la ventana tampoco muestra el nombre del destinatario de un paquete ajeno.
     */
    private function paqueteIncidencia(array $datos): ?Package
    {
        $paquete = Package::query()->find((int) ($datos['paquete'] ?? 0));

        return $paquete !== null && Permisos::puedeAnotarIncidencia($paquete) ? $paquete : null;
    }

    /** Avisa que el rol de esta persona no puede hacer eso (la pantalla ya no le muestra el botón: llegó por otro lado). */
    protected function sinPermiso(?string $detalle = null): bool
    {
        Notification::make()->title('Tu rol no puede hacer eso')->body($detalle)->danger()->send();

        return false;
    }

    /** El paquete a domicilio pendiente que indica la ventana (por "paquete" => id). */
    private function paqueteDomicilio(array $datos): ?Package
    {
        return Package::query()
            ->where('domicilio', true)
            ->where('estado', '!=', 'entregado')
            ->find((int) ($datos['paquete'] ?? 0));
    }

    private function tituloPaquete(array $datos): ?string
    {
        $paquete = $this->paqueteDomicilio($datos);

        return $paquete ? $paquete->codigo . ' · ' . $paquete->destinatario_nombre : null;
    }

    /**
     * Lo que dice "Cobrar" debajo del monto: de dónde sale el precio sugerido (a qué distancia queda y
     * qué tramo de la tarifa le toca). Por calle si la ruta está calculada; si no, con la distancia
     * estimada (y por qué). Más lejos que el último tramo no hay precio.
     *
     * @param  array{km: float, km_calle: float, por_calle: bool, minutos: ?int, precio: ?float, tramo?: ?array{desde_km: float, hasta_km: float, precio: float}}|null  $sugerencia
     */
    private static function textoSugerido(?array $sugerencia): string
    {
        if ($sugerencia === null) {
            return 'Este paquete todavía no tiene ubicación en el mapa: no hay precio sugerido.';
        }

        // "4,1" y "10" (sin ",0")
        $km = fn (float $valor): string => str_replace(',0', '', number_format($valor, 1, ',', ''));
        $distancia = $sugerencia['por_calle']
            ? $km($sugerencia['km_calle']) . ' km por calle'
            : 'unos ' . $km($sugerencia['km_calle']) . ' km por calle (estimado: '
                . (RutaPorCalle::activa() ? 'no se pudo calcular la ruta' : 'falta la clave de openrouteservice') . ')';

        if ($sugerencia['precio'] === null) {
            $tarifa = TarifaDomicilio::config();

            return 'Queda a ' . $distancia . ', más lejos que el último tramo (' . $km($tarifa['cobertura_km']) . ' km): '
                . ($tarifa['fuera_de_zona'] === 'sin_cobertura'
                    ? 'no se hace domicilio a esa distancia.'
                    : 'el precio se acuerda con el cliente.');
        }

        $tramo = $sugerencia['tramo'] ?? null;

        return 'Queda a ' . $distancia . ': '
            . ($tramo !== null ? 'le toca el tramo de ' . TarifaDomicilio::km($tramo['desde_km']) . ' a ' . TarifaDomicilio::km($tramo['hasta_km']) . ' km, ' : '')
            . CobroDomicilio::bs($sugerencia['precio']) . '. Es el precio sugerido: lo puedes cambiar.';
    }

    /**
     * $qr: dirección del QR de cobro vigente, para tenerlo a mano mientras se espera el pago.
     * $envios: cómo van los mensajes de cobro enviados por WhatsApp (ID del mensaje => estado).
     */
    private function datosPaquete(Package $p, ?string $qr = null, array $envios = []): array
    {
        $estado = EstadoDomicilio::de($p);
        // En pantalla, un cobro pendiente con comprobante se muestra como "Pago por confirmar"
        $visible = EstadoDomicilio::enMapa($p);
        $porConfirmar = $visible === EstadoDomicilio::POR_CONFIRMAR;
        // Con el comprobante en mano ya no importa cómo fue el envío del cobro
        $envio = $porConfirmar ? null : CobroDomicilio::envio($p, $envios[$p->domicilio_cobro_wamid ?? ''] ?? null);
        $ubicado = $p->domicilio_lat !== null && $p->domicilio_lng !== null;
        $sugerencia = $ubicado ? TarifaDomicilio::sugerir((float) $p->domicilio_lat, (float) $p->domicilio_lng) : null;
        $promocion = ($sugerencia['precio'] ?? null) !== null ? Promociones::activa() : null;
        $pendiente = $p->estado !== 'entregado';
        // Lo que cada rol puede hacer con este paquete (App\Support\Permisos): la página muestra solo esos botones
        $cobra = Permisos::puede(Permisos::COBRAR);

        $digitos = preg_replace('/\D+/', '', (string) $p->destinatario_telefono);
        if (strlen($digitos) === 8) {
            $digitos = '591' . $digitos;
        }

        // El cobro que espera el pago: si el sistema se lo puede enviar por su cuenta o, con el envío automático
        // encendido, qué se lo impide (el cliente no escribió en las últimas 24 horas, pidió la baja, falta el QR).
        // Así la ficha lo dice de entrada, y no recién al tocar "Enviar cobro". Son pocos paquetes a la vez
        $cobroPendiente = $cobra && $estado === 'esperando_pago' && ! $porConfirmar;
        $impedimento = $cobroPendiente && CobroWhatsapp::activo() ? CobroWhatsapp::impedimento($p) : null;
        // A mano se puede cuando hay a quién escribirle y un QR que mandarle (se mira solo si hace falta decirlo)
        $aMano = $impedimento !== null && $digitos !== '' && QrCobro::existe() && ! QrCobro::vencido();
        // Si el cobro ya se le envió, lo que el sistema no puede es mandarlo otra vez: no es algo que falte hacer
        $yaEnviado = (bool) ($envio['enviado'] ?? false);

        return [
            'id' => $p->id,
            'codigo' => $p->codigo,
            'nombre' => $p->destinatario_nombre,
            'telefono' => strlen($digitos) === 11 && str_starts_with($digitos, '591') ? substr($digitos, 3) : $p->destinatario_telefono,
            'llamar' => $digitos !== '' ? 'tel:+' . $digitos : null,
            'whatsapp' => $digitos !== '' ? 'https://wa.me/' . $digitos : null,
            'direccion' => $p->domicilio_direccion,
            // Dónde espera en la oficina y el número de su talón (casilleros, 19 de noviembre): de ahí lo saca el
            // repartidor antes de salir ("Sácalos de: C8 (2)…") y ahí vuelve si el cliente no estaba. Su lugar lo
            // espera mientras va en ruta. Entregado, ya no está en ninguno
            'casillero' => $pendiente && filled($p->ubicacion) ? \App\Services\Casilleros::normalizar($p->ubicacion) : null,
            'talon' => \App\Services\ListaEntregas::numero($p),
            'lat' => $ubicado ? (float) $p->domicilio_lat : null,
            'lng' => $ubicado ? (float) $p->domicilio_lng : null,
            'km' => $sugerencia['km'] ?? null,
            // Solo si la ruta ya está calculada; si no, la página muestra la distancia en línea recta
            'km_calle' => ($sugerencia['por_calle'] ?? false) ? $sugerencia['km_calle'] : null,
            'monto' => $p->domicilio_monto !== null ? (float) $p->domicilio_monto : null,
            // Con una promoción encendida, el sugerido ya viene con el descuento, como en «Cobrar» (App\Services\Promociones)
            'sugerido' => $promocion !== null ? Promociones::precio($promocion, (float) $sugerencia['precio']) : ($sugerencia['precio'] ?? null),
            'promocion' => $promocion?->nombre,
            // La promoción con la que se cobró, si se cobró con una
            'promocion_cobro' => $p->domicilio_monto !== null ? Promociones::nombre($p->domicilio_promocion_id) : null,
            'estado' => $visible,
            'orden' => EstadoDomicilio::orden($visible),
            'sin_fecha' => $p->domicilio_fecha === null,
            'tocado_hoy' => $p->updated_at?->toDateString() === now(self::ZONA_HORARIA)->toDateString(),
            'repartidor' => $p->repartidor?->name ?? $p->domicilio_repartidor,
            'repartidor_id' => $p->domicilio_repartidor_id !== null ? (int) $p->domicilio_repartidor_id : null,
            'entregado' => $p->fecha_entrega?->copy()->setTimezone(self::ZONA_HORARIA)->format('H:i'),
            // Dónde se entregó (la ubicación del celular al confirmar) y a qué distancia de la del cliente
            'lugar' => LugarDeEntrega::de($p),
            'llegar' => $ubicado ? 'https://www.google.com/maps/dir/?api=1&destination=' . $p->domicilio_lat . ',' . $p->domicilio_lng : null,
            // Se entrega lo que ya está pagado, y desde el 28 de noviembre también lo que tiene el cobro enviado y se
            // cobra en la puerta (efectivo o QR). Un domicilio en camino lo entrega quien reparte; uno que volvió ("no
            // estaba") se entrega en la oficina, si el cliente va
            'entregar' => $pendiente && (
                (in_array($estado, EstadoDomicilio::EN_RUTA, true) && Permisos::puedeRepartir($p))
                || ($estado === 'no_estaba' && Permisos::puede(Permisos::REGISTRAR))
                || Permisos::puedeCobrarEnLaPuerta($p)
            )
                ? EntregaPaquete::getUrl(['paquete' => $p->id, 'desde' => static::DESDE])
                : null,
            'entregar_texto' => $pendiente && CobroDomicilio::seCobraEnLaPuerta($p)
                ? 'Entregar y cobrar ' . CobroDomicilio::bs(CobroDomicilio::totalEnLaPuerta($p))
                : 'Entregar',
            'no_estaba' => $pendiente && in_array($estado, EstadoDomicilio::EN_RUTA, true) && Permisos::puedeRepartir($p),
            'asignar' => $pendiente && Permisos::puedeAsignar($p),
            'cobro' => CobroDomicilio::texto($p),
            // El cliente pidió recogerlo en la oficina cuando ya no se podía pasar solo (en camino o con el pago por
            // confirmar): lo ven el personal y quien lo lleva, en el mapa y en Mi ruta
            'aviso_cliente' => DevolucionDomicilio::aviso($p),
            // "por_vencer" (23 horas o más sin pago), "vencido" o null: la página lo destaca
            'cobro_alerta' => CobroDomicilio::alerta($p),
            'cobro_alerta_texto' => CobroDomicilio::alertaTexto($p),
            'cobrar' => $cobra && CobroDomicilio::puedeCobrar($p),
            'cobrar_texto' => match ($estado) {
                'esperando_pago' => 'Cambiar monto',
                'vencido' => 'Volver a cobrar',
                'no_estaba' => 'Cobrar otro domicilio',
                default => 'Cobrar',
            },
            'confirmar' => $cobra && CobroDomicilio::puedeConfirmar($p),
            'quitar' => $cobra && CobroDomicilio::puedeQuitar($p),
            // Para enviarle el cobro; con el comprobante ya recibido no hace falta
            'cobro_whatsapp' => $cobra && $estado === 'esperando_pago' && ! $porConfirmar && $digitos !== ''
                ? 'https://wa.me/' . $digitos . '?text=' . rawurlencode(CobroDomicilio::mensaje($p))
                : null,
            'qr' => $cobra && $estado === 'esperando_pago' && ! $porConfirmar ? $qr : null,
            // El envío del cobro: si ya salió, si falta, y si el sistema lo puede enviar por su cuenta
            'envio' => $envio['texto'] ?? null,
            'envio_alerta' => $envio['alerta'] ?? false,
            'cobro_enviado' => $envio['enviado'] ?? false,
            'cobro_auto' => $cobroPendiente && CobroWhatsapp::activo() && $impedimento === null,
            'cobro_auto_falta' => match (true) {
                $impedimento === null => null,
                $yaEnviado => $impedimento . ' El sistema no puede enviárselo otra vez' . ($aMano ? ': si hace falta, envíaselo a mano.' : '.'),
                default => $impedimento . ' El sistema no puede enviarle el cobro' . ($aMano ? ': envíaselo a mano.' : '.'),
            },
            // El comprobante que envió el cliente por WhatsApp
            'comprobante' => ComprobantePago::texto($p),
            'comprobante_url' => $cobra ? ComprobantePago::url($p) : null,
            // Lleva a editar el paquete, que es del administrador (PackageResource::canEdit)
            'ver' => PackageResource::canEdit($p) ? $this->urlPaquete($p) : null,
            // "Anotar incidencia": administradores y caja en cualquiera; el repartidor, en los suyos
            'incidencia' => Permisos::puedeAnotarIncidencia($p),
        ];
    }

    private function urlPaquete(Package $p): ?string
    {
        foreach (['view', 'edit'] as $pagina) {
            if (PackageResource::hasPage($pagina)) {
                return PackageResource::getUrl($pagina, ['record' => $p]);
            }
        }

        return null;
    }

    protected function fechaValida(string $fecha): string
    {
        try {
            return Carbon::createFromFormat('Y-m-d', $fecha)->toDateString();
        } catch (\Throwable) {
            return now(self::ZONA_HORARIA)->toDateString();
        }
    }
}
