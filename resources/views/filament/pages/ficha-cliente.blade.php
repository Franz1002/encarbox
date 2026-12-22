<x-filament-panels::page>
    @php
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/ficha-cliente.css') }}">
    @endassets

    {{-- La ficha de un cliente (App\Filament\Pages\FichaCliente): todo lo de un destinatario, por su celular. --}}
    @if ($total === 0)
        <x-filament::section>
            <p class="eb-fc__vacio">No hay paquetes para el celular {{ $celular !== '' ? $celular : '(sin celular)' }}.</p>
        </x-filament::section>
    @else
        <div class="eb-fc">
            <header class="eb-fc__cabeza">
                <div class="eb-fc__quien">
                    <h2 class="eb-fc__nombre">{{ $nombre }}</h2>
                    <p class="eb-fc__celular">{{ $celular }}
                        @if ($baja)<span class="eb-fc__marca eb-fc__marca--mal">Pidió no recibir avisos por WhatsApp</span>@if ($bajaUrl) <a class="eb-fc__enlace" href="{{ $bajaUrl }}">Quitarlo</a>@endif @endif
                    </p>
                    @if ($nombres->count() > 1)
                        <p class="eb-fc__otros">También registrado como: {{ $nombres->slice(1)->implode(', ') }}</p>
                    @endif
                </div>
                <div class="eb-fc__acciones">
                    @if ($conversacion)
                        <x-filament::button tag="a" :href="$conversacion" icon="heroicon-o-chat-bubble-left-right" color="gray">Ver la conversación</x-filament::button>
                    @endif
                    @if ($whatsapp)
                        <x-filament::button tag="a" :href="$whatsapp" target="_blank" icon="heroicon-o-arrow-top-right-on-square" color="gray">Escribirle por WhatsApp</x-filament::button>
                    @endif
                </div>
            </header>

            <div class="eb-fc__numeros">
                <div class="eb-fc__numero"><span>Paquetes</span><strong>{{ $total }}</strong></div>
                <div class="eb-fc__numero"><span>En la oficina</span><strong>{{ $enOficina }}</strong></div>
                <div class="eb-fc__numero"><span>A domicilio</span><strong>{{ $aDomicilio }}</strong></div>
                <div class="eb-fc__numero"><span>Entregados</span><strong>{{ $entregados }}</strong></div>
                <div class="eb-fc__numero"><span>Lo que pagó</span><strong>{{ \App\Services\CobroDomicilio::bs($pagado) }}</strong></div>
            </div>

            @if ($direccion)
                <x-filament::section>
                    <x-slot name="heading">Su última dirección de domicilio</x-slot>
                    <p class="eb-fc__texto">{{ $direccion['referencia'] }}</p>
                    <p class="eb-fc__nota">Del paquete {{ $direccion['codigo'] }} ·
                        <a class="eb-fc__enlace" href="{{ $direccion['mapa'] }}" target="_blank" rel="noopener">Ver en Google Maps</a></p>
                </x-filament::section>
            @endif

            @if ($incidencias->isNotEmpty() || $calificaciones->isNotEmpty())
                <div class="eb-fc__dos">
                    @if ($incidencias->isNotEmpty())
                        <x-filament::section>
                            <x-slot name="heading">Incidencias</x-slot>
                            <ul class="eb-fc__lista">
                                @foreach ($incidencias as $i)
                                    <li>
                                        <strong>{{ \App\Models\Incidencia::TIPOS[$i->tipo] ?? $i->tipo }}</strong> · {{ $i->codigo }}
                                        <span class="eb-fc__marca {{ $i->estado === \App\Models\Incidencia::ABIERTA ? 'eb-fc__marca--mal' : '' }}">{{ $i->estado === \App\Models\Incidencia::ABIERTA ? 'Abierta' : 'Resuelta' }}</span>
                                        <span class="eb-fc__nota">{{ \Illuminate\Support\Str::limit((string) $i->descripcion, 120) }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </x-filament::section>
                    @endif
                    @if ($calificaciones->isNotEmpty())
                        <x-filament::section>
                            <x-slot name="heading">Calificaciones</x-slot>
                            <ul class="eb-fc__lista">
                                @foreach ($calificaciones as $c)
                                    <li>
                                        <span class="eb-fc__estrellas" aria-label="{{ $c->estrellas }} de 5">{{ $c->estrellasTexto() }}</span> · {{ $c->codigo }}
                                        @if ($c->comentario)<span class="eb-fc__nota">«{{ $c->comentario }}»</span>@endif
                                    </li>
                                @endforeach
                            </ul>
                        </x-filament::section>
                    @endif
                </div>
            @endif

            <x-filament::section>
                <x-slot name="heading">Sus paquetes</x-slot>
                @if ($total > count($paquetes))
                    <x-slot name="description">Los {{ count($paquetes) }} más nuevos.</x-slot>
                @endif
                <ul class="eb-fc__paquetes">
                    @foreach ($paquetes as $p)
                        <li class="eb-fc__paquete">
                            <a class="eb-fc__codigo" href="{{ $p['url'] }}">{{ $p['codigo'] }}</a>
                            <span class="eb-fc__estado">{{ $p['estado'] }}@if ($p['casillero'] !== '') · {{ $p['casillero'] }}@endif</span>
                            <span class="eb-fc__nota">{{ $p['fecha'] }} · {{ $p['talon'] }}@if ($p['remitente'] !== '') · De {{ $p['remitente'] }}@endif</span>
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        </div>
    @endif
</x-filament-panels::page>
