<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/ayudar-registrar.css') }}">
    @endassets

    {{-- Registrar entre varios (App\Filament\Pages\AyudarARegistrar): los registros abiertos en una PC con «Capturar con
         celulares». Se pone al día sola cada 5 segundos (wire:poll: no cuenta como uso de la sesión). --}}
    <div class="eb-ayudar" wire:poll.5s>
        <p class="eb-ayudar__intro">
            Cuando alguien toca «Capturar con celulares» en Registrar paquete, su registro aparece aquí. Entra y manda
            paquetes con una foto de la etiqueta o escribiéndolos: llegan a su lista en la PC, y esa persona registra
            todo junto, en un solo recibo.
        </p>

        @forelse ($registros as $registro)
            <a class="eb-ayudar__registro" href="{{ $registro['url'] }}" wire:key="ayudar-{{ $loop->index }}-{{ $registro['desde'] }}">
                <span class="eb-ayudar__texto">
                    <strong class="eb-ayudar__titulo">
                        {{ $registro['tuyo'] ? 'Tu registro en la PC' : "Registro de {$registro['pc']}" }}{{ filled($registro['remitente']) ? ' · ' . $registro['remitente'] : '' }}
                    </strong>
                    <span class="eb-ayudar__datos">
                        {{ $registro['total'] === 1 ? '1 paquete' : $registro['total'] . ' paquetes' }} · desde las {{ $registro['desde'] }}
                    </span>
                    @if ($registro['celulares'] !== [])
                        <span class="eb-ayudar__datos">Con el celular: {{ implode(', ', $registro['celulares']) }}</span>
                    @endif
                </span>
                <span class="eb-ayudar__boton">{{ $registro['tuyo'] ? 'Entrar' : 'Ayudar' }}</span>
            </a>
        @empty
            <div class="eb-ayudar__vacio">
                <x-filament::icon icon="heroicon-o-user-group" class="eb-ayudar__vacio-icono" />
                <p><strong>Ahora nadie está registrando con celulares.</strong></p>
                <p>En la PC: Registrar paquete → «Capturar con celulares». Esta página se pone al día sola: el registro aparece aquí en unos segundos.</p>
            </div>
        @endforelse
    </div>
</x-filament-panels::page>
