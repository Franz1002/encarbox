<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));

        // En la lista: la hora si es de hoy; si no, el día
        $cuando = fn ($momento): string => $momento->isToday()
            ? $momento->format('H:i')
            : ($momento->isYesterday() ? 'Ayer' : $momento->locale('es')->isoFormat('D MMM'));

        // Los separadores de día dentro de la conversación
        $dia = fn ($momento): string => $momento->isToday()
            ? 'Hoy'
            : ($momento->isYesterday() ? 'Ayer' : $momento->locale('es')->isoFormat('D [de] MMMM'));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/whatsapp-panel.css') }}">
    @endassets

    {{-- Cada 10 segundos: lo nuevo, y lo da por leído solo si alguien la está mirando (Conversaciones::refrescar) --}}
    <div class="wa {{ $telefono ? 'wa--abierta' : '' }}"
        wire:poll.10s="refrescar(!! (window.EncarboxSesion && window.EncarboxSesion.mirando && window.EncarboxSesion.mirando(120)))">
        {{-- Las personas --}}
        <aside class="wa-lista" aria-label="Conversaciones">
            <div class="wa-buscar">
                <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                    <x-filament::input type="search" wire:model.live.debounce.400ms="buscar"
                        placeholder="Nombre o celular" aria-label="Buscar una conversación" />
                </x-filament::input.wrapper>
            </div>

            @if ($lista->isEmpty())
                <p class="wa-vacio">
                    {{ $buscar !== '' ? 'No hay conversaciones con ese nombre o celular.' : 'Todavía no hay mensajes. Aparecen aquí cuando el sistema envía un aviso o un cliente escribe.' }}
                </p>
            @else
                <ul class="wa-personas">
                    @foreach ($lista as $c)
                        <li wire:key="wa-c-{{ $c['telefono'] }}">
                            <button type="button" wire:click="abrir('{{ $c['telefono'] }}')"
                                class="wa-persona {{ $telefono === $c['telefono'] ? 'wa-persona--elegida' : '' }}"
                                @if ($telefono === $c['telefono']) aria-current="true" @endif>
                                <span class="wa-persona__arriba">
                                    <span class="wa-persona__nombre">{{ $c['nombre'] ?? $c['numero'] }}</span>
                                    <span class="wa-persona__hora">{{ $cuando($c['cuando']) }}</span>
                                </span>
                                <span class="wa-persona__abajo">
                                    <span class="wa-persona__texto">{{ $c['mio'] ? 'Encarbox: ' : '' }}{{ $c['texto'] }}</span>
                                    @if ($c['sin_leer'] > 0 && $telefono !== $c['telefono'])
                                        <span class="wa-persona__nuevos" title="Mensajes sin leer">{{ $c['sin_leer'] }}</span>
                                    @endif
                                </span>
                                @if ($c['nombre'])
                                    <span class="wa-persona__numero">{{ $c['numero'] }}</span>
                                @endif
                            </button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </aside>

        {{-- Los mensajes --}}
        <section class="wa-hilo" aria-label="Mensajes">
            @if (! $contacto)
                <div class="wa-elige">
                    <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="wa-elige__icono" />
                    <p>Elige una conversación para leerla.</p>
                    <p class="wa-elige__nota">Aquí está todo lo que entra y sale por el número de avisos de Encarbox.</p>
                </div>
            @else
                <header class="wa-cabecera">
                    <button type="button" class="wa-volver" wire:click="cerrar" aria-label="Volver a la lista">
                        <x-filament::icon icon="heroicon-m-arrow-left" class="wa-volver__icono" />
                    </button>
                    <div class="wa-cabecera__quien">
                        <strong>{{ $contacto['nombre'] ?? $contacto['numero'] }}</strong>
                        <span>{{ $contacto['numero'] }}@if ($contacto['de_baja']) · pidió no recibir mensajes @endif</span>
                    </div>
                    <a class="wa-cabecera__llamar" href="tel:+{{ $contacto['telefono'] }}">Llamar</a>
                </header>

                <div class="wa-mensajes" x-data
                    x-init="$nextTick(() => $el.scrollTop = $el.scrollHeight)"
                    x-on:wa-al-final.window="$nextTick(() => $el.scrollTop = $el.scrollHeight)">
                    @php $diaAnterior = null; @endphp
                    @foreach ($hilo as $m)
                        @if ($diaAnterior !== $m['cuando']->toDateString())
                            @php $diaAnterior = $m['cuando']->toDateString(); @endphp
                            <div class="wa-dia" wire:key="wa-d-{{ $diaAnterior }}"><span>{{ $dia($m['cuando']) }}</span></div>
                        @endif

                        <div wire:key="wa-m-{{ $m['id'] }}" class="wa-globo {{ $m['mio'] ? 'wa-globo--mio' : 'wa-globo--suyo' }} {{ $m['fallo'] ? 'wa-globo--fallo' : '' }}">
                            @if ($m['etiqueta'] || $m['paquete'])
                                <span class="wa-globo__etiqueta">
                                    {{ $m['etiqueta'] }}@if ($m['etiqueta'] && $m['paquete']) · @endif{{ $m['paquete'] ? 'Paquete ' . $m['paquete'] : '' }}
                                </span>
                            @endif
                            <p class="wa-globo__texto">{{ $m['texto'] }}</p>
                            @if ($m['fallo'])
                                <p class="wa-globo__fallo">No llegó. {{ $m['fallo'] }}</p>
                            @endif
                            <span class="wa-globo__pie">
                                @if ($m['mio']){{ $m['autor'] }} · @endif{{ $m['cuando']->format('H:i') }}@if ($m['estado'] && ! $m['fallo']) · {{ $m['estado'] }}@endif
                            </span>
                        </div>
                    @endforeach
                </div>

                <footer class="wa-responder">
                    @if (! $activo)
                        <p class="wa-responder__nota">El envío por WhatsApp está apagado en este sistema: solo se puede leer.</p>
                    @elseif ($abiertaHasta)
                        <form wire:submit="enviar" class="wa-responder__form">
                            <textarea wire:model="texto" rows="1" maxlength="{{ $largoMaximo }}" class="wa-responder__campo"
                                placeholder="Escribe una respuesta" aria-label="Respuesta"
                                x-data x-on:keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); $wire.enviar() }"></textarea>
                            <x-filament::button type="submit" icon="heroicon-m-paper-airplane" wire:loading.attr="disabled" wire:target="enviar">
                                Enviar
                            </x-filament::button>
                        </form>
                        <p class="wa-responder__nota">
                            Puedes responder gratis hasta
                            {{ $abiertaHasta->isToday() ? 'hoy' : 'mañana' }} a las {{ $abiertaHasta->format('H:i') }}.
                            El cliente lo recibe desde el número de avisos.
                        </p>
                    @else
                        <p class="wa-responder__nota wa-responder__nota--cerrada">
                            No se le puede escribir ahora: WhatsApp solo deja responder durante las 24 horas siguientes al último mensaje del cliente.
                            Cuando vuelva a escribir, se abre de nuevo.
                        </p>
                    @endif
                </footer>
            @endif
        </section>
    </div>
</x-filament-panels::page>
