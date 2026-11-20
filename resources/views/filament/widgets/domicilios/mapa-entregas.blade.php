<x-filament-widgets::widget>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
        $descripcion = ($enMapa === 1 ? '1 entrega' : $enMapa . ' entregas') . ', donde las pidió el cliente. Los anillos son los tramos de precio.'
            . ($sinUbicacion > 0 ? ($sinUbicacion === 1 ? ' 1 sin ubicación no está en el mapa.' : ' ' . $sinUbicacion . ' sin ubicación no están en el mapa.') : '');
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('vendor/leaflet/leaflet.css') }}">
        <link rel="stylesheet" href="{{ $v('css/mapa-encarbox.css') }}">
        <link rel="stylesheet" href="{{ $v('css/reporte-domicilios.css') }}">
        <script src="{{ $v('vendor/leaflet/leaflet.js') }}"></script>
        {{-- El giro del mapa (se apaga en "Uso de mapas"). Tiene que cargar después de Leaflet y antes del mapa --}}
        @if (\App\Services\UsoMapas::giroActivo())
            <script src="{{ $v('vendor/leaflet-rotate/leaflet-rotate-src.js') }}"></script>
        @endif
        <script src="{{ $v('js/mapa-encarbox.js') }}"></script>
        <script src="{{ $v('js/mapa-entregas.js') }}"></script>
    @endassets

    <x-filament::section heading="Dónde entregamos" :description="$enMapa > 0 ? $descripcion : null">
        @if ($enMapa === 0)
            <p class="rd-vacio">Sin entregas con ubicación en este período.</p>
        @else
            {{-- Al cambiar el período cambia la clave: Livewire reemplaza el bloque y el mapa se arma de nuevo --}}
            <div class="rd-mapa" wire:ignore wire:key="mapa-entregas-{{ $clave }}" x-data="mapaEntregas(@js($config))">
                <div x-ref="mapa"></div>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
