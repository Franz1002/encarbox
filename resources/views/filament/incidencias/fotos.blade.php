{{--
    Las fotos de una incidencia (App\Services\Incidencias), en su detalle y en el del paquete: chicas, una al lado de
    la otra; cada una se abre en grande en otra pestaña. Vienen por una ruta con sesión (IncidenciaFotoController).
    Estilos en public/css/incidencias.css.
--}}
@php
    $urls = \App\Services\Incidencias::urlsFotos($getRecord());
@endphp

{{-- Dentro del envoltorio de Filament: así lleva su etiqueta ("Fotos") y el mismo espacio que lo demás --}}
<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    <div class="eb-inc-fotos">
        @foreach ($urls as $i => $url)
            <a href="{{ $url }}" target="_blank" rel="noopener" class="eb-inc-foto" title="Ver la foto {{ $i + 1 }} en grande">
                <img src="{{ $url }}" alt="Foto {{ $i + 1 }} de la incidencia" loading="lazy">
            </a>
        @endforeach
    </div>
</x-dynamic-component>
