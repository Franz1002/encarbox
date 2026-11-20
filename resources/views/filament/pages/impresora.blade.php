{{-- "Impresora" (App\Filament\Pages\Impresora): cómo está la impresora térmica de la oficina y sus tickets. Se actualiza
     sola cada 10 segundos (eso no cuenta como uso de la sesión). Colores del panel (--eb-… y los tonos de Filament); el
     estado se dice también en palabras. Estilos en public/css/impresora.css --}}
<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
        $color = $estado['estado'] === 'conectada' ? 'verde' : ($estado['abierta'] ? 'rojo' : 'gris');
        $hora = fn ($momento) => $momento ? \App\Services\ColaImpresion::cuando($momento) : '';
        $quien = fn ($t) => $t->usuario?->name ? \App\Filament\Pages\Casilleros::nombreCorto((string) $t->usuario->name) : null;
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/impresora.css') }}">
    @endassets

    <div class="im" wire:poll.10s>
        <section class="im-estado im-estado--{{ $color }}" aria-live="polite">
            <x-filament::icon icon="heroicon-o-printer" class="im-estado__icono" />
            <div class="im-estado__textos">
                <p class="im-estado__titulo">
                    <span class="im-punto" aria-hidden="true"></span>
                    {{ $estado['texto'] }}
                </p>
                <p class="im-estado__detalle">{{ $estado['detalle'] }}</p>

                @if ($estado['estado'] !== 'conectada')
                    @if ($estado['abierta'])
                        <p class="im-estado__ayuda">
                            En la PC de la oficina, revisa que la ventana «Impresora de Encarbox» esté abierta (puede estar
                            minimizada, abajo en la barra de tareas) y que haya internet. Si no está, ábrela con doble clic en
                            «impresora-encarbox.bat». Los tickets esperan y salen solos cuando vuelve.
                        </p>
                    @else
                        <p class="im-estado__ayuda">La oficina está cerrada: que no esté conectada es lo normal. Los tickets esperan y salen al abrir.</p>
                    @endif
                @endif
            </div>
        </section>

        <section class="im-bloque">
            <h2 class="im-bloque__titulo">Cortes de hoy</h2>
            @if ($cortes === [])
                <p class="im-vacio">Ninguno.</p>
            @else
                <ul class="im-cortes">
                    @foreach ($cortes as $corte)
                        <li>
                            @if ($corte['hasta'])
                                De {{ $corte['desde']->format('H:i') }} a {{ $corte['hasta']->format('H:i') }}
                            @else
                                Desde las {{ $corte['desde']->format('H:i') }}, <strong>sigue sin responder</strong>
                            @endif
                            {{-- Uno corto se dice en segundos: "De 12:04 a 12:04 · 1 min" confunde --}}
                            <span class="im-gris">· {{ $corte['segundos'] < 60 ? $corte['segundos'] . ' s' : $corte['minutos'] . ' min' }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
            <p class="im-nota">Es un corte cuando la PC de la oficina pasa más de {{ \App\Services\ColaImpresion::SEGUNDOS_SIN_NOTICIAS }} segundos sin responder.</p>
        </section>

        @if ($noSalieron->isNotEmpty())
            <section class="im-bloque im-bloque--problema">
                <h2 class="im-bloque__titulo">No salieron <span class="im-cuenta">{{ $noSalieron->count() }}</span></h2>
                <ul class="im-tickets">
                    @foreach ($noSalieron as $t)
                        <li class="im-ticket" wire:key="im-no-{{ $t->id }}">
                            <div class="im-ticket__datos">
                                <p class="im-ticket__que">{{ $t->descripcion }}</p>
                                <p class="im-ticket__meta">
                                    Pedido {{ $hora($t->created_at) }}@if ($quien($t)) por {{ $quien($t) }}@endif
                                </p>
                                <p class="im-ticket__estado im-ticket__estado--{{ $t->estado === \App\Models\Impresion::FALLIDA ? 'rojo' : 'ambar' }}">
                                    @if ($t->estado === \App\Models\Impresion::FALLIDA)
                                        La impresora falló {{ $t->intentos }} {{ $t->intentos === 1 ? 'vez' : 'veces' }}@if ($t->error): {{ $t->error }}@endif
                                    @else
                                        Venció: esperó más de {{ $t->sin_vencer ? $diasTalones . ' días' : $horasDeEspera . ' horas' }} sin salir
                                    @endif
                                </p>
                            </div>
                            <div class="im-ticket__acciones">
                                <x-filament::button size="sm" icon="heroicon-m-arrow-path" wire:click="mountAction('otraVez', { impresion: {{ (int) $t->id }} })">
                                    Volver a imprimir
                                </x-filament::button>
                                <x-filament::button size="sm" color="gray" wire:click="mountAction('quitar', { impresion: {{ (int) $t->id }} })">
                                    Quitar
                                </x-filament::button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="im-bloque">
            <h2 class="im-bloque__titulo">En espera @if ($enEspera->isNotEmpty())<span class="im-cuenta im-cuenta--gris">{{ $enEspera->count() }}</span>@endif</h2>
            @if ($enEspera->isEmpty())
                <p class="im-vacio">Nada: todo lo pedido ya salió.</p>
            @else
                <ul class="im-tickets">
                    @foreach ($enEspera as $t)
                        <li class="im-ticket" wire:key="im-espera-{{ $t->id }}">
                            <div class="im-ticket__datos">
                                <p class="im-ticket__que">{{ $t->descripcion }}</p>
                                <p class="im-ticket__meta">
                                    Pedido {{ $hora($t->created_at) }}@if ($quien($t)) por {{ $quien($t) }}@endif
                                    · {{ $t->sin_vencer ? 'espera hasta ' . $diasTalones . ' días' : 'espera hasta ' . $horasDeEspera . ' horas' }}
                                </p>
                                @if ($t->intentos > 0)
                                    <p class="im-ticket__estado im-ticket__estado--ambar">
                                        La impresora falló {{ $t->intentos }} {{ $t->intentos === 1 ? 'vez' : 'veces' }}@if ($t->error): {{ $t->error }}@endif. Lo vuelve a intentar.
                                    </p>
                                @endif
                            </div>
                            <div class="im-ticket__acciones">
                                <x-filament::button size="sm" color="gray" wire:click="mountAction('quitar', { impresion: {{ (int) $t->id }} })">
                                    Quitar
                                </x-filament::button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="im-bloque">
            <h2 class="im-bloque__titulo">Impresos hoy @if ($impresos->isNotEmpty())<span class="im-cuenta im-cuenta--gris">{{ $impresos->count() }}</span>@endif</h2>
            @if ($impresos->isEmpty())
                <p class="im-vacio">Todavía ninguno.</p>
            @else
                <ul class="im-tickets im-tickets--compacta">
                    @foreach ($impresos as $t)
                        <li class="im-ticket" wire:key="im-impreso-{{ $t->id }}">
                            <div class="im-ticket__datos">
                                <p class="im-ticket__que">{{ $t->descripcion }}</p>
                                <p class="im-ticket__meta">
                                    Salió a las {{ $t->impresa_at?->format('H:i') }}@if ($quien($t)) · lo pidió {{ $quien($t) }}@endif
                                </p>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
            <p class="im-nota">Los tickets se borran a los 2 días: llevan datos de clientes. Para imprimir otra vez un recibo o un talón, usa «Reimprimir» en Paquetes.</p>
        </section>
    </div>
</x-filament-panels::page>
