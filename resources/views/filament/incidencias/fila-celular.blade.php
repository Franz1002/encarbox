{{--
    Una incidencia en la lista, en el celular (IncidenciaResource::table): todo en una sola columna, así el estado se
    ve sin mover la tabla de costado. En la computadora van las columnas de siempre. Estilos en public/css/incidencias.css.
--}}
@php
    $incidencia = $getRecord();
    $abierta = $incidencia->abierta();
@endphp

<div class="eb-inc-cel">
    <div class="eb-inc-cel__cab">
        <span class="eb-inc-cel__tipo">{{ $incidencia->tipoTexto() }}</span>
        <x-filament::badge :color="$abierta ? 'danger' : 'success'" :icon="$abierta ? 'heroicon-m-exclamation-circle' : 'heroicon-m-check-circle'">
            {{ $abierta ? 'Abierta' : 'Resuelta' }}
        </x-filament::badge>
    </div>
    <div class="eb-inc-cel__paquete">
        <span class="eb-inc-cel__codigo">{{ $incidencia->codigo }}</span>
        {{ $incidencia->paquete?->destinatario_nombre ?? 'El paquete se borró' }}
    </div>
    <p class="eb-inc-cel__texto">{{ \Illuminate\Support\Str::limit($incidencia->descripcion, 120) }}</p>
    @unless ($abierta)
        <p class="eb-inc-cel__resolucion">{{ \Illuminate\Support\Str::limit((string) $incidencia->resolucion, 120) }}</p>
    @endunless
    <div class="eb-inc-cel__meta">{{ \App\Services\Incidencias::cuando($incidencia->created_at) }}</div>
</div>
