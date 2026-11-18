{{--
    Un paquete en la lista de Paquetes del celular. Los textos los arma PackageResource::datosDeTarjeta():
    aquí solo se acomodan. El estilo está en public/css/app-movil.css (.eb-tj…).

    Va todo con <span>: la tarjeta entera es un botón (al tocarla se abre el detalle) y dentro de un
    botón no van bloques. Los tres puntos y "Entregar" los pone la tabla, fuera de esta vista.
--}}
@php
    $t = $getState();
    [$insignia, $color, $icono] = $t['insignia'];
@endphp

<span class="eb-tj">
    <span class="eb-tj-cabecera">
        <span class="eb-tj-codigo">{{ $t['codigo'] }}</span>
        <x-filament::badge :color="$color" :icon="$icono">{{ $insignia }}</x-filament::badge>
    </span>

    <span class="eb-tj-quien">
        <span class="eb-tj-persona">
            <span class="eb-tj-nombre">{{ $t['nombre'] }}</span>
            <span class="eb-tj-celular">{{ $t['celular'] }}</span>
            {{-- Si ya se le escribió a los 7 días sin recoger (App\Services\PaquetesSinRecoger) --}}
            @if ($t['escrito'] ?? null)
                <span class="eb-tj-celular">{{ $t['escrito'] }}</span>
            @endif
        </span>

        {{-- Lo que hay que saber para ir a buscarlo: por eso va grande y aparte --}}
        @if ($t['casillero'])
            <span class="eb-tj-casillero">
                <span class="eb-tj-rotulo">Casillero</span>
                <span class="eb-tj-casillero-valor">{{ $t['casillero'] }}</span>
            </span>
        @endif
    </span>

    @if ($t['datos'] || $t['avisos'])
        <span class="eb-tj-datos">
            @foreach ($t['datos'] as [$rotulo, $valor])
                <span class="eb-tj-dato"><span class="eb-tj-rotulo">{{ $rotulo }}</span> {{ $valor }}</span>
            @endforeach

            {{-- Varios bultos o frágil: van aquí y no al final de la descripción, donde un texto largo los cortaría --}}
            @foreach ($t['avisos'] as $aviso)
                <span class="eb-tj-dato eb-tj-aviso">{{ $aviso }}</span>
            @endforeach
        </span>
    @endif

    @if ($t['direccion'])
        <span class="eb-tj-direccion">
            <x-filament::icon icon="heroicon-m-map-pin" class="eb-tj-pin" />
            <span class="eb-tj-corta">{{ $t['direccion'] }}</span>
        </span>
    @endif

    <span class="eb-tj-paquete eb-tj-corta">{{ $t['paquete'] }}</span>
</span>
