{{-- La barra de abajo del celular y el aviso para instalar la app.
     PwaServiceProvider los agrega al final de cada página del panel, para quien ya inició sesión.
     En pantallas anchas no se ven: ahí está el menú de siempre (lo decide css/app-movil.css). --}}
@if ($botones !== [])
    {{-- Aviso para instalar: en Android con un toque; en iPhone se explica dónde está la opción --}}
    <div class="eb-instalar" x-data="instalarApp()" x-show="visible" x-cloak role="region" aria-label="Instalar la app">
        <img class="eb-instalar-icono" src="/img/pwa/icono-192.png" alt="" width="44" height="44">
        <div class="eb-instalar-texto">
            <strong>Instala Encarbox en tu celular</strong>
            <span x-show="modo === 'boton'">Se abre como una app, a pantalla completa.</span>
            <span x-show="modo === 'pasos'">Toca el botón Compartir del navegador y elige «Agregar a inicio».</span>
        </div>
        <div class="eb-instalar-botones">
            <button type="button" class="eb-instalar-no" x-on:click="despues()" x-text="modo === 'pasos' ? 'Entendido' : 'Ahora no'"></button>
            <button type="button" class="eb-instalar-si" x-show="modo === 'boton'" x-on:click="instalar()">Instalar</button>
        </div>
    </div>

    <nav class="eb-barra" aria-label="Accesos principales" x-data>
        @foreach ($botones as $boton)
            @php
                // Lo que lee un lector de pantalla: el nombre y, si hay, el aviso con su número
                $nombre = $boton['etiqueta'] . ($boton['insignia'] ? '. ' . ($boton['aviso'] ?? 'Avisos') . ': ' . $boton['insignia'] : '');
            @endphp

            @if ($boton['menu'])
                {{-- "Más" abre el menú completo del panel --}}
                <button type="button" class="eb-barra-boton" aria-label="Más: abrir el menú completo" x-on:click="$store.sidebar.open()">
                    <span class="eb-barra-pastilla">
                        <x-filament::icon :icon="$boton['icono']" class="eb-barra-icono" />
                    </span>
                    <span class="eb-barra-texto">{{ $boton['etiqueta'] }}</span>
                </button>
            @else
                <a href="{{ $boton['url'] }}" aria-label="{{ $nombre }}" @class(['eb-barra-boton', 'eb-barra-activo' => $boton['activo']]) @if ($boton['activo']) aria-current="page" @endif>
                    <span class="eb-barra-pastilla">
                        <x-filament::icon :icon="$boton['activo'] ? $boton['icono_activo'] : $boton['icono']" class="eb-barra-icono" />
                        @if ($boton['insignia'])
                            <span class="eb-barra-insignia" aria-hidden="true">{{ $boton['insignia'] }}</span>
                        @endif
                    </span>
                    <span class="eb-barra-texto">{{ $boton['etiqueta'] }}</span>
                </a>
            @endif
        @endforeach
    </nav>
@endif
