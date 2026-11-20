<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/qr-cobro.css') }}">
    @endassets

    <div class="qr-cobro">
        {{-- El QR que está en uso --}}
        <x-filament::section>
            <x-slot name="heading">QR actual</x-slot>
            <x-slot name="description">Es el que recibe el cliente para pagar su domicilio por adelantado.</x-slot>

            @if ($qr && $url)
                <a class="qr-cobro-marco" href="{{ $url }}" target="_blank" rel="noopener" title="Ver en grande">
                    <img src="{{ $url }}" alt="QR de cobro actual">
                </a>

                <div class="qr-cobro-datos">
                    @if ($estado['texto'])
                        <p class="qr-cobro-estado {{ $estado['nivel'] }}">{{ $estado['texto'] }}</p>
                    @endif
                    @if ($subido)
                        <p>{{ $subido }}</p>
                    @endif
                </div>

                <div class="qr-cobro-acciones">
                    <x-filament::button tag="a" color="gray" icon="heroicon-m-arrows-pointing-out" :href="$url" target="_blank" rel="noopener">
                        Ver en grande
                    </x-filament::button>
                    <x-filament::button tag="a" color="gray" icon="heroicon-m-arrow-down-tray" :href="$descarga">
                        Descargar
                    </x-filament::button>
                </div>
            @elseif ($qr)
                {{-- Solo pasa si las rutas del sistema quedaron guardadas de antes --}}
                <div class="qr-cobro-vacio">
                    <p class="qr-cobro-estado">El QR está cargado, pero no se puede mostrar.</p>
                    <p>Falta actualizar las rutas del sistema: ejecuta <code>php artisan optimize:clear</code>.</p>
                </div>
            @else
                <div class="qr-cobro-vacio">
                    <p class="qr-cobro-estado falta">Todavía no hay un QR cargado.</p>
                    <p>Súbelo para poder enviarlo a los clientes cuando se cobra un domicilio.</p>
                </div>
            @endif
        </x-filament::section>

        {{-- Subirlo o reemplazarlo: solo el administrador. Caja lo mira --}}
        @if ($puedeCambiar)
            <x-filament-panels::form wire:submit="guardar">
                {{ $this->form }}

                <x-filament-panels::form.actions :actions="$this->getFormActions()" />
            </x-filament-panels::form>
        @else
            <p class="qr-cobro-nota">Solo un administrador sube o cambia el QR.</p>
        @endif
    </div>
</x-filament-panels::page>
