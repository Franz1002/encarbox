<x-filament-panels::page>
    @php
        $estados = \App\Filament\Resources\PackageResource::ESTADOS_RECEPCION;
        $metodos = \App\Filament\Resources\PackageResource::METODOS_PAGO;
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    {{-- "Escanear": la cámara lee el QR del talón o del ticket. La biblioteca que lee los QR se carga recién al tocarlo --}}
    @assets
        <link rel="stylesheet" href="{{ $v('css/escanear-talon.css') }}">
        <script src="{{ $v('js/escanear-talon.js') }}"></script>
    @endassets

    {{-- "eb-entrega": en el celular ocupa el ancho de la pantalla (css/app-movil.css). Sin eso, el campo de
         búsqueda no se achica y toda la página queda más ancha que la pantalla, con "Buscar" cortado --}}
    <div class="max-w-2xl mx-auto space-y-4 eb-entrega">

        {{-- Buscador --}}
        <div class="eb-card">
            <p class="eb-eyebrow mb-3">Buscar paquete</p>

            <div class="relative">
                {{-- "ebe-fila": en celulares angostos, "Escanear" pasa abajo, a todo el ancho (css/escanear-talon.css) --}}
                <div class="flex gap-2 ebe-fila">
                    {{-- Lo escrito queda en la página al instante (wire:model, sin .live) y va al servidor 200 ms después
                         de la última tecla, para las sugerencias. Con wire:model.live.debounce, un lector USB (que escribe
                         todo y da Enter en un instante) buscaba con el buscador todavía en "ENB-", y lo escrito llegaba
                         después y cerraba el paquete. Con Enter, lo escrito va junto con "buscar" y la espera se cancela --}}
                    {{-- data-eb-buscador: al cerrar "Escanear" en la computadora, el foco vuelve aquí (escanear-talon.js) --}}
                    <input
                        type="text"
                        data-eb-buscador
                        wire:model="busqueda"
                        x-data="{ espera: null }"
                        x-on:input="clearTimeout(espera); espera = setTimeout(() => $wire.$commit(), 200)"
                        x-on:keydown.enter="clearTimeout(espera)"
                        wire:keydown.enter="buscar"
                        placeholder="ENB-XXXXXX o escanea el adhesivo"
                        class="fi-input eb-mono flex-1 rounded-lg border-0 ring-1 eb-campo px-4 py-3 text-lg uppercase tracking-widest focus:ring-2 transition"
                        style="--tw-ring-color: var(--eb-accent); min-width: 0;"
                        autocomplete="off"
                        autofocus
                    >
                    <x-filament::button wire:click="buscar" size="lg" icon="heroicon-o-arrow-right">
                        Buscar
                    </x-filament::button>
                    {{-- Abre la cámara (la ventana de abajo). Un lector USB no necesita esto: escribe en el buscador --}}
                    <x-filament::button
                        color="gray"
                        size="lg"
                        icon="heroicon-o-qr-code"
                        class="ebe-boton"
                        x-on:click="$dispatch('eb-escanear')"
                    >
                        Escanear
                    </x-filament::button>
                </div>

                @if ($this->sugerencias->count() > 0)
                    <div
                        x-data
                        x-transition:enter="transition ease-out duration-100"
                        x-transition:enter-start="opacity-0"
                        x-transition:enter-end="opacity-100"
                        class="absolute z-10 mt-2 w-full rounded-lg border eb-borde eb-flotante shadow-xl overflow-hidden"
                    >
                        @foreach ($this->sugerencias as $sugerencia)
                            <button
                                type="button"
                                wire:click="seleccionar({{ $sugerencia->id }})"
                                class="w-full flex items-center justify-between text-left px-4 py-3 eb-opcion border-b last:border-b-0 eb-borde transition"
                            >
                                <span class="eb-mono font-medium tracking-wider">{{ $sugerencia->codigo }}</span>
                                <span class="text-sm text-gray-500">{{ $sugerencia->destinatario_nombre }}</span>
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>

        {{-- Resultado --}}
        @if ($paquete)
            @php
                $pendiente = $paquete->estado === 'pendiente';
                $dias = $paquete->diasAlmacenaje();
                $periodo = (int) config('encarbox.periodo_dias');
                $periodos = $paquete->periodosAlmacenaje();
                $cobro = $this->cobro;
                $cobradoEnEntrega = (float) $paquete->recargo_cobrado + ($paquete->domicilio ? (float) $paquete->domicilio_monto : 0);
                // Lo que puede hacer el rol de esta persona (App\Support\Permisos)
                $sinPermiso = $this->sinPermisoEntrega;
                $atiendeCaja = \App\Support\Permisos::puede(\App\Support\Permisos::REGISTRAR);
                $cobraDomicilios = \App\Support\Permisos::puede(\App\Support\Permisos::COBRAR);
                // Pagó la entrega a domicilio y prefirió recogerlo aquí (App\Services\DevolucionDomicilio)
                $pidioDevolucion = $paquete->devolucion_pedida_at?->copy()->setTimezone(config('app.timezone'));
            @endphp

            <div wire:key="paquete-{{ $paquete->id }}" class="eb-fade-in eb-card space-y-4">
                <div class="flex justify-between items-center flex-wrap gap-3">
                    <div>
                        <span class="eb-code-chip">{{ $paquete->codigo }}</span>
                        <p class="text-xs text-gray-500 mt-1.5">
                            Registrado {{ $paquete->created_at->diffForHumans() }}
                            @if ($paquete->lote) · Recibo {{ $paquete->lote }} @endif
                        </p>
                    </div>

                    @if ($pendiente)
                        <span class="eb-pill-pending">
                            <span class="w-1.5 h-1.5 rounded-full bg-current"></span>
                            Pendiente
                        </span>
                    @else
                        <x-filament::badge :color="match ($paquete->estado) { 'entregado' => 'success', 'devuelto', 'enviado' => 'gray', 'en_camino' => 'info', default => 'danger' }" size="lg">
                            {{ match (true) { $paquete->estado === 'devuelto' => 'Devuelto al remitente', $paquete->estado === 'enviado' => \App\Services\EnvioAOtroLugar::etiqueta($paquete), $paquete->enCamino() => \App\Services\Traslados::enCaminoA($paquete), default => ucfirst($paquete->estado) } }}
                        </x-filament::badge>
                    @endif
                </div>

                {{-- Lo que pidió su vendedora (App\Services\SolicitudesPaquete). Avisa, pero se puede entregar: lo eligió Franz --}}
                @if ($pendiente && \App\Services\SolicitudesPaquete::pideDevolucion($paquete))
                    <div role="alert" class="rounded-lg px-4 py-3" style="background:rgba(var(--warning-500), .14); box-shadow:0 0 0 1px rgba(var(--warning-500), .6);">
                        <p class="font-semibold">La vendedora pidió que se lo devuelvan</p>
                        <p class="text-sm mt-1">Consúltale antes de entregarlo: {{ $paquete->remitente_nombre }}@if ($atiendeCaja), al {{ \App\Support\Telefono::corto($paquete->remitente_telefono) }}@endif. Si está de acuerdo, puedes entregarlo.</p>
                    </div>
                @endif
                @if ($atiendeCaja && ($otroCelular = \App\Services\SolicitudesPaquete::abierta($paquete, 'celular')))
                    <div role="alert" class="rounded-lg px-4 py-3" style="background:rgba(var(--warning-500), .14); box-shadow:0 0 0 1px rgba(var(--warning-500), .6);">
                        <p class="font-semibold">La vendedora dice que el celular está mal</p>
                        <p class="text-sm mt-1">Dice que es el {{ \App\Support\Telefono::corto($otroCelular->celular) }}. Si es así, corrígelo primero en Paquetes, con «Celular mal».</p>
                    </div>
                @endif

                <div class="border-t eb-borde pt-1">
                    <div class="eb-row">
                        <span class="text-gray-500">Destinatario</span>
                        <span class="font-medium text-right">{{ $paquete->destinatario_nombre }}</span>
                    </div>
                    {{-- Mientras espera: dónde está y el número de su talón, para sacar el correcto entre varios. En ruta,
                         entregado o abandonado ya no está en su casillero --}}
                    <div class="eb-row">
                        <span class="text-gray-500">Casillero</span>
                        <span class="text-right">
                            <span class="eb-mono font-semibold" style="font-size:1.25rem;">{{ $pendiente && filled($paquete->ubicacion) && ! \App\Services\Casilleros::vaEnRuta($paquete) ? $paquete->ubicacion : '—' }}</span>
                            <span class="text-gray-500 text-sm"> · Paquete {{ \App\Services\ListaEntregas::numero($paquete) }}</span>
                        </span>
                    </div>
                    @if ($this->otrosDelDestinatario !== [])
                        <div class="eb-row">
                            <span class="text-gray-500">También tiene</span>
                            <span class="font-medium text-right">
                                @foreach ($this->otrosDelDestinatario as $otro)
                                    @if ($otro['enRuta'])
                                        <span class="block">
                                            <span class="eb-mono">{{ $otro['talon'] }}</span> en camino
                                        </span>
                                    @else
                                        {{-- Se abre tocándolo: el buscador no entiende "#1025" --}}
                                        <x-filament::link tag="button" class="block" wire:click="seleccionar({{ (int) $otro['id'] }})">
                                            <span class="eb-mono">{{ $otro['talon'] }}</span>
                                            {{ $otro['casillero'] ? 'en ' . $otro['casillero'] : 'sin casillero' }}
                                        </x-filament::link>
                                    @endif
                                @endforeach
                                <span class="block text-xs text-gray-500">Toca uno para entregarlo.</span>
                            </span>
                        </div>
                    @endif
                    <div class="eb-row">
                        <span class="text-gray-500">Descripción</span>
                        <span class="font-medium text-right">{{ $paquete->descripcion }}</span>
                    </div>
                    <div class="eb-row">
                        <span class="text-gray-500">Bultos</span>
                        <span class="font-medium text-right">{{ $paquete->bultos }}</span>
                    </div>
                    <div class="eb-row">
                        <span class="text-gray-500">Llegó en</span>
                        <span class="font-medium text-right">
                            {{ $estados[$paquete->estado_recepcion] ?? $paquete->estado_recepcion }}
                            @if ($paquete->fragil) · FRÁGIL @endif
                        </span>
                    </div>
                    @if (filled($paquete->observaciones))
                        <div class="eb-row">
                            <span class="text-gray-500">Observaciones</span>
                            <span class="font-medium text-right">{{ $paquete->observaciones }}</span>
                        </div>
                    @endif
                    <div class="eb-row">
                        <span class="text-gray-500">Tarifa de almacenaje</span>
                        <span class="eb-mono font-semibold text-right" style="color:var(--eb-accent);">Bs. {{ number_format($paquete->costo_almacenaje, 2) }} por {{ $periodo }} días</span>
                    </div>
                    <div class="eb-row">
                        <span class="text-gray-500">Días de almacenaje</span>
                        <span class="font-medium text-right">{{ $dias }}</span>
                    </div>
                    @if ($paquete->domicilio)
                        <div class="eb-row">
                            <span class="text-gray-500">Entrega a domicilio</span>
                            <span class="font-medium text-right">{{ $paquete->domicilio_direccion }}</span>
                        </div>
                    @endif
                </div>

                @if ($pendiente)

                    {{-- Cobro al destinatario: almacenaje y domicilio --}}
                    <div style="border:1px solid var(--eb-accent-line); background:var(--eb-accent-soft); border-radius:.5rem; padding:.75rem 1rem;">
                        <p class="eb-eyebrow mb-2">Cobro al destinatario</p>

                        <div class="eb-row">
                            <div>
                                <span class="font-medium">Almacenaje</span>
                                <p class="text-xs text-gray-500">{{ $periodos }} período(s) de {{ $periodo }} días × Bs. {{ number_format($paquete->costo_almacenaje, 2) }}</p>
                                @if ($paquete->unaTarifaPorElParo())
                                    {{-- encarbox.almacenaje_una_tarifa_hasta: por el paro del transporte, una sola tarifa --}}
                                    <p class="text-xs text-gray-500">Lleva {{ $dias }} días, pero por el paro se cobra una sola tarifa hasta el {{ \App\Support\Domicilio::fechaLegible(\Illuminate\Support\Carbon::parse(config('encarbox.almacenaje_una_tarifa_hasta'))) }}.</p>
                                @endif
                                @if (\App\Services\PagoRemitente::pagado($paquete))
                                    {{-- Lo pagó el remitente al dejarlo (App\Services\PagoRemitente): ya está descontado --}}
                                    <p class="text-xs text-gray-500">Lo pagó el remitente al dejarlo: {{ \App\Services\PagoRemitente::texto($paquete) }} (los primeros {{ $periodo }} días).</p>
                                    @if ($cobro['adelantado'] > (float) $paquete->remitente_pago + 0.001)
                                        <p class="text-xs text-gray-500">Además ya pagó Bs. {{ number_format($cobro['adelantado'] - (float) $paquete->remitente_pago, 2) }} por adelantado.</p>
                                    @endif
                                @elseif ($cobro['adelantado'] > 0)
                                    <p class="text-xs text-gray-500">Ya pagó Bs. {{ number_format($cobro['adelantado'], 2) }} por adelantado.</p>
                                @endif
                            </div>
                            <div class="flex gap-2" style="align-items:center;">
                                @if ($editarAlmacenaje)
                                    <input
                                        type="text"
                                        inputmode="decimal"
                                        wire:model.live.debounce.400ms="almacenajeMonto"
                                        class="fi-input eb-mono rounded-lg border-0 ring-1 eb-campo px-3 py-2 text-right focus:ring-2 transition"
                                        style="width:7rem;"
                                    >
                                    <x-filament::button size="xs" color="gray" wire:click="cancelarEdicionAlmacenaje">
                                        Cancelar
                                    </x-filament::button>
                                @else
                                    <span class="eb-mono font-semibold" style="color:var(--eb-accent);">Bs. {{ number_format($cobro['calculado'], 2) }}</span>
                                    @if ($atiendeCaja)
                                        <x-filament::button size="xs" color="gray" icon="heroicon-o-pencil-square" wire:click="activarEdicionAlmacenaje">
                                            Editar
                                        </x-filament::button>
                                    @endif
                                @endif
                            </div>
                        </div>

                        @if ($editarAlmacenaje)
                            <div style="padding:.25rem 0 .5rem;">
                                <p class="text-xs text-gray-500" style="margin-bottom:.25rem;">Calculado por el sistema: Bs. {{ number_format($cobro['calculado'], 2) }}. Si cambias el monto, el motivo es obligatorio.</p>
                                <input
                                    type="text"
                                    wire:model="almacenajeMotivo"
                                    placeholder="Motivo del cambio de monto"
                                    class="fi-input w-full rounded-lg border-0 ring-1 eb-campo px-3 py-2 focus:ring-2 transition"
                                >
                            </div>
                        @endif

                        @if ($paquete->domicilio)
                            <div class="eb-row">
                                <div>
                                    <span class="font-medium">Entrega a domicilio</span>
                                    <p class="text-xs text-gray-500">{{ $paquete->domicilio_direccion }}</p>
                                    @if ($cobro['prepago'])
                                        <p class="text-xs text-gray-500">{{ \App\Services\CobroDomicilio::texto($paquete) }}</p>
                                    @else
                                        <p class="text-xs text-gray-500">Todavía no está pagado: cóbralo ahora, en efectivo o por QR.</p>
                                    @endif
                                </div>
                                <div class="flex gap-2" style="align-items:center;">
                                    @if ($cobro['prepago'])
                                        <span class="eb-mono font-semibold" style="color:var(--eb-accent);">Pagado</span>
                                    @elseif (! \App\Support\Permisos::puede(\App\Support\Permisos::REGISTRAR))
                                        {{-- El repartidor cobra lo que fijó el personal al enviar el cobro --}}
                                        <span class="eb-mono font-semibold">Bs. {{ number_format((float) $paquete->domicilio_monto, 2) }}</span>
                                    @else
                                        <span class="text-xs text-gray-500">Bs.</span>
                                        <input
                                            type="text"
                                            inputmode="decimal"
                                            wire:model.live.debounce.400ms="domicilioMonto"
                                            class="fi-input eb-mono rounded-lg border-0 ring-1 eb-campo px-3 py-2 text-right focus:ring-2 transition"
                                            style="width:7rem;"
                                        >
                                    @endif
                                </div>
                            </div>
                            {{-- Ya pagado y sin salir: si el cliente lo recoge aquí, se le devuelve el domicilio al entregarlo --}}
                            @if ($cobraDomicilios && \App\Services\DevolucionDomicilio::puedePasarAOficina($paquete))
                                <div style="padding-bottom:.25rem;">
                                    <x-filament::button
                                        size="xs"
                                        color="gray"
                                        wire:click="recogeEnOficina"
                                        wire:confirm="¿El cliente lo recoge en la oficina? Deja de ser a domicilio (sale del mapa) y al entregarlo le devuelves Bs. {{ number_format((float) $paquete->domicilio_monto, 2) }}."
                                    >
                                        Lo recoge en la oficina
                                    </x-filament::button>
                                </div>
                            @endif
                            @if ($cobraDomicilios && \App\Services\CobroDomicilio::puedeQuitar($paquete))
                                <div style="padding-bottom:.25rem;">
                                    <x-filament::button
                                        size="xs"
                                        color="gray"
                                        wire:click="quitarDomicilio"
                                        wire:confirm="¿El cliente vino a la oficina? El paquete deja de ser a domicilio."
                                    >
                                        Retira en oficina: quitar el domicilio
                                    </x-filament::button>
                                </div>
                            @endif
                            @if (! $sinPermiso)
                            <div style="padding:.5rem 0;">
                                <p class="text-xs text-gray-500" style="margin-bottom:.25rem;">¿Quién lleva el paquete? (por defecto, tú)</p>
                                <select
                                    wire:model="domicilioRepartidorId"
                                    class="fi-input w-full rounded-lg border-0 ring-1 eb-campo px-3 py-2 focus:ring-2 transition"
                                >
                                    @foreach ($this->repartidores as $id => $nombre)
                                        <option value="{{ $id }}">{{ $nombre }}</option>
                                    @endforeach
                                </select>
                            </div>
                            @endif
                        @endif

                        @if (! $sinPermiso)
                        <div style="border-top:1px solid var(--eb-border-strong); margin-top:.5rem; padding-top:.75rem;">
                            <p class="eb-eyebrow mb-1">Total a cobrar hoy</p>
                            <p class="eb-mono" style="font-size:1.5rem; font-weight:700; color:var(--eb-accent);">Bs. {{ number_format($cobro['total'], 2) }}</p>
                            @if ($cobro['prepago'] && $cobro['total'] <= 0)
                                <p class="text-xs text-gray-500">Ya está pagado por adelantado: no se cobra nada.</p>
                            @elseif (\App\Services\PagoRemitente::pagado($paquete) && $cobro['total'] <= 0)
                                <p class="text-xs text-gray-500">Lo pagó el remitente: no se cobra nada.</p>
                            @endif

                            @if ($cobro['total'] > 0)
                                <div class="flex gap-2" style="margin-top:.75rem;">
                                    @foreach ($metodos as $clave => $etiqueta)
                                        <x-filament::button
                                            size="sm"
                                            wire:click="$set('metodoCobro', '{{ $clave }}')"
                                            :color="$metodoCobro === $clave ? 'primary' : 'gray'"
                                        >
                                            {{ $etiqueta }}
                                        </x-filament::button>
                                    @endforeach
                                </div>

                                {{-- Un domicilio que se cobra en la puerta, por QR: el QR de cobro en la pantalla, para que el cliente
                                     lo escanee desde este celular (28 de noviembre). El sistema no ve el banco: se mira su comprobante --}}
                                @if ($paquete->domicilio && ! $cobro['prepago'] && $metodoCobro === 'qr')
                                    @php $qrCobro = \App\Services\QrCobro::vencido() ? null : \App\Services\QrCobro::url(); @endphp
                                    <div class="eb-qr-puerta">
                                        @if ($qrCobro)
                                            <img src="{{ $qrCobro }}" alt="QR de cobro" class="eb-qr-puerta__img">
                                            <p class="eb-qr-puerta__monto">Que lo escanee con su app del banco y pague <strong>Bs. {{ number_format($cobro['total'], 2) }}</strong></p>
                                            <p class="text-xs text-gray-500">Antes de entregar, mira su comprobante: el monto, el nombre de la cuenta y la hora de hoy.</p>
                                        @else
                                            <p class="text-sm" style="color:var(--eb-danger);">{{ \App\Services\QrCobro::existe() ? 'El QR de cobro venció' : 'No hay un QR de cobro cargado' }}: cóbrale en efectivo.</p>
                                        @endif
                                    </div>
                                @endif

                                <label style="display:flex; align-items:center; gap:.5rem; margin-top:.75rem; cursor:pointer;">
                                    <input type="checkbox" wire:model.live="cobroConfirmado" style="accent-color:#e8a33d; width:1.1rem; height:1.1rem;">
                                    <span>{{ $metodoCobro === 'qr' ? 'Ya me pagó Bs. ' . number_format($cobro['total'], 2) . ' por QR (vi su comprobante)' : 'Ya cobré Bs. ' . number_format($cobro['total'], 2) }}</span>
                                </label>
                            @endif
                        </div>
                        @endif
                    </div>

                    {{-- Lo que pagó por la entrega a domicilio: se le devuelve con el paquete. Aparte del cobro, porque va al revés --}}
                    @if ($cobro['devolucion'] > 0 && ! $sinPermiso)
                        <div style="border:1px solid var(--eb-border-strong); background:var(--eb-surface-2); border-radius:.5rem; padding:.75rem 1rem;">
                            <p class="eb-eyebrow mb-1">Devolverle el domicilio</p>
                            <p class="text-xs text-gray-500">
                                Pagó la entrega a domicilio y prefirió recogerlo aquí@if ($pidioDevolucion) (lo pidió el {{ \App\Support\Domicilio::fechaLegible($pidioDevolucion) }} a las {{ $pidioDevolucion->format('H:i') }})@endif.
                                Se lo devuelves al entregarle el paquete.
                            </p>
                            <p class="eb-mono" style="font-size:1.5rem; font-weight:700; margin-top:.5rem;">Bs. {{ number_format($cobro['devolucion'], 2) }}</p>

                            <div class="flex gap-2" style="margin-top:.75rem;">
                                @foreach (['efectivo' => 'Efectivo', 'qr' => 'Transferencia'] as $clave => $etiqueta)
                                    <x-filament::button
                                        size="sm"
                                        wire:click="$set('metodoDevolucion', '{{ $clave }}')"
                                        :color="$metodoDevolucion === $clave ? 'primary' : 'gray'"
                                    >
                                        {{ $etiqueta }}
                                    </x-filament::button>
                                @endforeach
                            </div>

                            <label style="display:flex; align-items:center; gap:.5rem; margin-top:.75rem; cursor:pointer;">
                                <input type="checkbox" wire:model.live="devolucionConfirmada" style="accent-color:var(--eb-accent); width:1.1rem; height:1.1rem;">
                                <span>Ya le devolví Bs. {{ number_format($cobro['devolucion'], 2) }}</span>
                            </label>
                        </div>
                    @endif

                    @if ($sinPermiso)
                        {{-- Este rol no entrega este paquete: en lugar de "Confirmar entrega", el porqué --}}
                        <div class="border-t eb-borde pt-4">
                            <p class="eb-eyebrow mb-2">Entrega</p>
                            <p class="text-sm">{{ $sinPermiso }}</p>
                        </div>
                    @else

                    {{-- Quién retira --}}
                    <div class="border-t eb-borde pt-4">
                        <p class="eb-eyebrow mb-2">¿Quién retira el paquete?</p>

                        <div class="flex gap-2">
                            <x-filament::button
                                size="sm"
                                wire:click="$set('quienRetira', 'destinatario')"
                                :color="$quienRetira === 'destinatario' ? 'primary' : 'gray'"
                            >
                                El destinatario
                            </x-filament::button>
                            <x-filament::button
                                size="sm"
                                wire:click="$set('quienRetira', 'otro')"
                                :color="$quienRetira === 'otro' ? 'primary' : 'gray'"
                            >
                                Otra persona
                            </x-filament::button>
                        </div>

                        @if ($paquete->destinatario_ci)
                            <p class="text-xs text-gray-500" style="margin-top:.5rem;">Carnet registrado del destinatario: <span class="eb-mono">{{ $paquete->destinatario_ci }}</span>. Verifícalo.</p>
                        @endif

                        @if ($quienRetira === 'otro')
                            {{-- "eb-entrega-fila": en celulares angostos, un campo debajo del otro --}}
                            <div class="flex gap-2 eb-entrega-fila" style="margin-top:.75rem;">
                                <input
                                    type="text"
                                    wire:model="retiraNombre"
                                    placeholder="Nombre completo de quien retira"
                                    class="fi-input flex-1 rounded-lg border-0 ring-1 eb-campo px-4 py-3 focus:ring-2 transition"
                                >
                                <input
                                    type="text"
                                    wire:model="retiraCi"
                                    placeholder="Carnet"
                                    class="fi-input rounded-lg border-0 ring-1 eb-campo px-4 py-3 focus:ring-2 transition"
                                    style="width:9rem;"
                                >
                            </div>
                        @endif
                    </div>

                    {{-- Verificación del celular y confirmación --}}
                    <div class="border-t eb-borde pt-4">
                        {{-- El celular registrado, a la vista (28 de noviembre, a pedido de Franz): para comparar con lo que dicta el
                             cliente, que a veces da otro suyo. Lo ven quienes entregan; el cliente igual tiene que decirlo --}}
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 mb-2">
                            <p class="eb-eyebrow">Confirma el celular del destinatario para entregar</p>
                            <p class="text-sm text-gray-500" data-celular-registrado>
                                @if (filled($paquete->destinatario_telefono))
                                    Registrado: <span class="eb-mono font-semibold" style="color:var(--eb-text);">{{ \App\Support\Telefono::corto($paquete->destinatario_telefono) }}</span>
                                @else
                                    Sin celular registrado
                                @endif
                            </p>
                        </div>
                        {{-- En celulares angostos el botón va debajo del campo y a todo el ancho: es el toque principal de la pantalla --}}
                        <div class="flex gap-2 eb-entrega-fila">
                            {{-- Con el país a la izquierda (public/js/celular-pais.js): Bolivia si va sin código --}}
                            <span class="eb-celular flex-1" data-celular-grupo>
                                {!! \App\Support\Telefono::botonPais($telefonoVerificacion) !!}
                                <input
                                    type="text"
                                    inputmode="tel"
                                    autocomplete="off"
                                    data-celular
                                    wire:model="telefonoVerificacion"
                                    wire:keydown.enter="confirmarEntrega"
                                    placeholder="Celular del destinatario"
                                    aria-label="Celular del destinatario"
                                    class="fi-input w-full rounded-lg border-0 ring-1 eb-campo px-4 py-3 focus:ring-2 focus:ring-success-500 transition"
                                >
                            </span>
                            <x-filament::button wire:click="confirmarEntrega" color="success" size="lg" icon="heroicon-o-check-circle">
                                Confirmar entrega
                            </x-filament::button>
                        </div>

                        {{-- Domicilio: al confirmar se guarda dónde está el celular (public/js/ubicacion-en-vivo.js).
                             Desde una computadora no se guarda y la línea no aparece. wire:ignore: Livewire no la toca al actualizar --}}
                        @if ($paquete->domicilio)
                            <p class="eb-entrega-lugar" wire:ignore x-data="lugarDeEntrega()" x-show="texto" x-cloak :class="'eb-entrega-lugar-' + estado">
                                <x-filament::icon icon="heroicon-m-map-pin" class="eb-entrega-lugar-icono" />
                                <span x-text="texto"></span>
                            </p>
                        @endif
                    </div>
                    @endif

                @elseif ($paquete->enCamino())

                    {{-- Viaja entre sucursales (App\Services\Traslados): primero se recibe --}}
                    <div class="border-t eb-borde pt-3 space-y-3">
                        <p class="text-sm">{{ $sinPermiso }}</p>
                        @if (\App\Services\Traslados::puedeRecibir($paquete))
                            <x-filament::button tag="a" :href="\App\Filament\Pages\Traslados::getUrl()" icon="heroicon-o-arrows-right-left">
                                Ir a Traslados
                            </x-filament::button>
                        @endif
                    </div>

                @elseif ($paquete->estado === 'devuelto')

                    {{-- Se devolvió al remitente (App\Services\DevolucionRemitente): ya no se entrega --}}
                    <div class="border-t eb-borde pt-1">
                        <div class="eb-row">
                            <span class="text-gray-500">Devolución</span>
                            <span class="font-medium text-right">{{ \App\Services\DevolucionRemitente::resumen($paquete) }}</span>
                        </div>
                        <div class="eb-row">
                            <span class="text-gray-500">Por qué</span>
                            <span class="font-medium text-right">{{ $paquete->devuelto_motivo ?? '—' }}</span>
                        </div>
                    </div>

                @elseif ($paquete->estado === 'enviado')

                    {{-- Se despachó por flota (App\Services\EnvioAOtroLugar): a dónde y con quién, para decírselo a quien vino --}}
                    <div class="border-t eb-borde pt-1">
                        <div class="eb-row">
                            <span class="text-gray-500">Ya no está aquí</span>
                            <span class="font-medium text-right">{{ \App\Services\EnvioAOtroLugar::resumen($paquete) }}</span>
                        </div>
                        <div class="eb-row">
                            <span class="text-gray-500">Lo envió</span>
                            <span class="font-medium text-right">{{ $paquete->entregadoPor?->name ?? '—' }}</span>
                        </div>
                    </div>

                @elseif ($paquete->estado === 'entregado')

                    <div class="border-t eb-borde pt-1">
                        <div class="eb-row">
                            <span class="text-gray-500">Entregado el</span>
                            <span class="font-medium text-right">{{ $paquete->fecha_entrega?->format('d/m/Y H:i') }}</span>
                        </div>
                        <div class="eb-row">
                            <span class="text-gray-500">Entregado por</span>
                            <span class="font-medium text-right">{{ $paquete->entregadoPor?->name ?? '—' }}</span>
                        </div>
                        <div class="eb-row">
                            <span class="text-gray-500">Retiró</span>
                            <span class="font-medium text-right">
                                {{ $paquete->retirado_por ?? '—' }}
                                @if ($paquete->retirado_por_ci) (CI {{ $paquete->retirado_por_ci }}) @endif
                            </span>
                        </div>
                        <div class="eb-row">
                            <span class="text-gray-500">Almacenaje cobrado</span>
                            <span class="eb-mono font-semibold text-right" style="color:var(--eb-accent);">
                                Bs. {{ number_format((float) $paquete->recargo_cobrado, 2) }}
                                @if ($paquete->recargo_calculado !== null && (float) $paquete->recargo_calculado != (float) $paquete->recargo_cobrado)
                                    (calculado Bs. {{ number_format($paquete->recargo_calculado, 2) }})
                                @endif
                            </span>
                        </div>
                        @if ($paquete->recargo_motivo)
                            <div class="eb-row">
                                <span class="text-gray-500">Motivo del cambio</span>
                                <span class="font-medium text-right">{{ $paquete->recargo_motivo }}</span>
                            </div>
                        @endif
                        @if ($paquete->domicilio)
                            <div class="eb-row">
                                <span class="text-gray-500">Domicilio</span>
                                <span class="font-medium text-right">
                                    Bs. {{ number_format((float) $paquete->domicilio_monto, 2) }}
                                    · lo llevó {{ $paquete->domicilio_repartidor ?? '—' }}
                                </span>
                            </div>
                            @php $lugar = \App\Support\LugarDeEntrega::de($paquete); @endphp
                            @if ($lugar)
                                <div class="eb-row">
                                    <span class="text-gray-500">Dónde se entregó</span>
                                    {{-- En rojo si fue lejos de la ubicación del cliente: conviene preguntar qué pasó --}}
                                    <a href="{{ $lugar['mapa'] }}" target="_blank" rel="noopener" class="font-medium text-right" style="color: {{ $lugar['lejos'] ? 'var(--eb-danger)' : 'var(--eb-accent)' }};">{{ $lugar['texto'] }}</a>
                                </div>
                            @endif
                        @endif
                        @if ($paquete->devolucion_at)
                            <div class="eb-row">
                                <span class="text-gray-500">Devuelto del domicilio</span>
                                <span class="eb-mono font-semibold text-right">Bs. {{ number_format((float) $paquete->devolucion_monto, 2) }}</span>
                            </div>
                        @endif
                        @if ($paquete->metodo_pago_entrega)
                            <div class="eb-row">
                                <span class="text-gray-500">Cobrado con</span>
                                <span class="font-medium text-right">{{ $metodos[$paquete->metodo_pago_entrega] ?? $paquete->metodo_pago_entrega }}</span>
                            </div>
                        @endif
                        @if ($cobradoEnEntrega > 0 && $atiendeCaja)
                            <div style="padding-top:.75rem;">
                                <x-filament::button
                                    size="sm"
                                    color="gray"
                                    icon="heroicon-o-printer"
                                    wire:click="reimprimirComprobante"
                                >
                                    Imprimir comprobante
                                </x-filament::button>
                            </div>
                        @endif
                    </div>

                @endif
            </div>
        @endif
    </div>

    {{-- La ventana de "Escanear" (public/js/escanear-talon.js). wire:ignore: Livewire no la toca al actualizar la
         página, así la cámara no se corta mientras busca. Va fuera de las tarjetas para cubrir toda la pantalla --}}
    <div
        wire:ignore
        x-data="escanearTalon(@js(['biblioteca' => $v('vendor/qr-scanner/qr-scanner.min.js')]))"
        x-on:eb-escanear.window="abrir()"
        x-on:keydown.escape.window="abierto && cerrar()"
        x-on:keydown.window="abierto && tecla($event)"
    >
        <div class="ebe" x-show="abierto" x-cloak x-on:click.self="cerrar()">
            {{-- Como las ventanas de Filament, el foco no sale de la ventana, lo de atrás queda oculto para el lector de
                 pantalla y la página no se mueve. Lo hace escanear-talon.js y no x-trap: x-trap se activa 15 ms después
                 de abrir, y si la ventana se cerraba antes quedaba atrapando el foco en una ventana oculta --}}
            <div
                class="ebe-caja"
                role="dialog"
                aria-modal="true"
                aria-labelledby="ebe-titulo"
                tabindex="-1"
                x-ref="caja"
            >
                <div class="ebe-cabecera">
                    <p id="ebe-titulo" class="ebe-titulo">Escanear el talón</p>
                    <button type="button" class="ebe-cerrar" x-on:click="cerrar()" aria-label="Cerrar">
                        <x-filament::icon icon="heroicon-m-x-mark" class="ebe-cerrar-icono" />
                    </button>
                </div>

                {{-- La cámara: el video lo pone escanear-talon.js, uno nuevo cada vez que se abre --}}
                <div class="ebe-marco" x-show="! error">
                    <div class="ebe-camara" x-ref="camara"></div>
                    <p class="ebe-abriendo" x-show="estado === 'cargando'">Abriendo la cámara…</p>
                </div>

                <p class="ebe-aviso" x-show="! error" x-text="aviso" x-bind:class="{ 'ebe-aviso-ajeno': ajeno }" aria-live="polite"></p>

                {{-- Por qué no se puede usar la cámara, y qué hacer --}}
                <div class="ebe-error" x-show="error" role="alert">
                    <x-filament::icon icon="heroicon-o-video-camera-slash" class="ebe-error-icono" />
                    <p class="ebe-error-titulo" x-text="error ? error.titulo : ''"></p>
                    <p class="ebe-error-detalle" x-text="error ? error.detalle : ''"></p>
                </div>

                {{-- wire:loading.attr="data-cargando": Filament deshabilita sus botones mientras la página espera al
                     servidor, y con la red colgada "Cancelar" no respondía. Estos no esperan a nadie: los maneja escanear-talon.js --}}
                <div class="ebe-botones">
                    <x-filament::button color="gray" icon="heroicon-o-bolt" x-show="linterna !== null && ! error" x-bind:disabled="ocupado" x-on:click="alternarLinterna()" wire:loading.attr="data-cargando">
                        <span x-text="linterna ? 'Apagar linterna' : 'Linterna'"></span>
                    </x-filament::button>
                    <x-filament::button color="gray" icon="heroicon-o-arrow-path" x-show="camaras.length > 1 && ! error" x-bind:disabled="ocupado" x-on:click="cambiarCamara()" wire:loading.attr="data-cargando">
                        Cambiar cámara
                    </x-filament::button>
                    <x-filament::button color="gray" x-show="error" x-on:click="volverAIntentar()" wire:loading.attr="data-cargando">
                        Volver a intentar
                    </x-filament::button>
                    <x-filament::button color="gray" x-on:click="cerrar()" wire:loading.attr="data-cargando">
                        Cancelar
                    </x-filament::button>
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>
