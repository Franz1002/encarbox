{{-- Paquetes → Traslados (App\Filament\Pages\Traslados, reglas en App\Services\Traslados): lo que viene en camino a esta
     oficina, para recibirlo escaneando o de una vez, y lo que se mandó y todavía no llegó. Usa la misma cámara en continuo
     y los mismos estilos que el Inventario (public/css/inventario.css) --}}
<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/escanear-talon.css') }}">
        <link rel="stylesheet" href="{{ $v('css/inventario.css') }}">
        <script src="{{ $v('js/escanear-talon.js') }}"></script>
    @endassets

    <div class="inv">
        <section class="inv-tarjeta">
            <h2 class="inv-h2">{{ $aqui ? 'Por llegar a ' . $aqui : 'Por llegar' }}{{ $porLlegar !== [] ? ' · ' . count($porLlegar) : '' }}</h2>

            @if ($porLlegar === [])
                <p class="inv-nota">No hay nada en camino. Al registrar un paquete, «¿Dónde lo recoge?» lo manda a otra sucursal y aparece aquí.</p>
            @else
                <x-filament::button
                    size="lg"
                    icon="heroicon-o-qr-code"
                    class="inv-escanear"
                    x-on:click="$dispatch('eb-escanear', {{ \Illuminate\Support\Js::from($contexto) }})"
                >
                    Escanear los que llegaron
                </x-filament::button>
                <p class="inv-nota inv-nota--centro">La cámara queda abierta: cada talón que escaneas queda recibido y le avisa a su destinatario.</p>

                {{-- data-eb-buscador: al cerrar la cámara en la computadora, el foco vuelve aquí, donde escribe el lector USB --}}
                <form class="inv-escrito" wire:submit="anotarEscrito">
                    <x-filament::input.wrapper class="inv-escrito__campo">
                        <x-filament::input
                            type="text"
                            wire:model="escrito"
                            data-eb-buscador
                            inputmode="text"
                            autocomplete="off"
                            placeholder="O escribe el talón: 1024"
                            aria-label="Número del talón o del paquete"
                        />
                    </x-filament::input.wrapper>
                    <x-filament::button type="submit" color="gray">Recibir</x-filament::button>
                </form>
            @endif

            @if ($ultima)
                <p class="inv-ultima inv-ultima--{{ $ultima['resultado'] }}" role="status">{{ $ultima['mensaje'] }}</p>
            @endif

            @include('filament.traslados.lista', ['filas' => $porLlegar])
        </section>

        @if ($enviados !== [])
            <section class="inv-tarjeta">
                <h2 class="inv-h2">Salieron de {{ $aqui }} · {{ count($enviados) }}</h2>
                <p class="inv-nota">Todavía no los recibieron en la otra sucursal.</p>
                @include('filament.traslados.lista', ['filas' => $enviados])
            </section>
        @endif
    </div>

    {{-- La ventana de la cámara, en continuo (public/js/escanear-talon.js). wire:ignore: Livewire no la toca al
         dibujar de nuevo la página con cada talón, así la cámara no se corta --}}
    <div
        wire:ignore
        x-data="escanearTalon({{ \Illuminate\Support\Js::from(['biblioteca' => $v('vendor/qr-scanner/qr-scanner.min.js'), 'continuo' => true, 'metodo' => 'escaneado']) }})"
        x-on:eb-escanear.window="abrir($event.detail)"
        x-on:keydown.escape.window="abierto && cerrar()"
        x-on:keydown.window="abierto && tecla($event)"
    >
        <div class="ebe" x-show="abierto" x-cloak x-on:click.self="cerrar()">
            <div class="ebe-caja" role="dialog" aria-modal="true" aria-labelledby="ebe-titulo" tabindex="-1" x-ref="caja">
                <div class="ebe-cabecera">
                    <p id="ebe-titulo" class="ebe-titulo">
                        <span>Recibir paquetes</span>
                        <span class="inv-ebe-cuenta" x-show="contexto && contexto.cuenta" x-text="contexto ? contexto.cuenta : ''"></span>
                    </p>
                    <button type="button" class="ebe-cerrar" x-on:click="cerrar()" aria-label="Cerrar">
                        <x-filament::icon icon="heroicon-m-x-mark" class="ebe-cerrar-icono" />
                    </button>
                </div>

                <div class="ebe-marco" x-show="! error">
                    <div class="ebe-camara" x-ref="camara"></div>
                    <p class="ebe-abriendo" x-show="estado === 'cargando'">Abriendo la cámara…</p>
                </div>

                <p
                    class="ebe-aviso inv-ebe-aviso"
                    x-show="! error"
                    x-text="aviso"
                    x-bind:class="ajeno ? 'ebe-aviso-ajeno' : (tono ? 'inv-ebe-aviso--' + tono : '')"
                    aria-live="polite"
                ></p>

                <div class="ebe-error" x-show="error" role="alert">
                    <x-filament::icon icon="heroicon-o-video-camera-slash" class="ebe-error-icono" />
                    <p class="ebe-error-titulo" x-text="error ? error.titulo : ''"></p>
                    <p class="ebe-error-detalle" x-text="error ? error.detalle : ''"></p>
                </div>

                <div class="ebe-botones">
                    <x-filament::button color="gray" icon="heroicon-o-bolt" x-show="linterna !== null && ! error" x-bind:disabled="ocupado" x-on:click="alternarLinterna()" wire:loading.attr="data-cargando">
                        <span x-text="linterna ? 'Apagar linterna' : 'Linterna'"></span>
                    </x-filament::button>
                    <x-filament::button color="gray" icon="heroicon-o-arrow-path" x-show="camaras.length > 1 && ! error" x-bind:disabled="ocupado" x-on:click="cambiarCamara()" wire:loading.attr="data-cargando">
                        Cambiar cámara
                    </x-filament::button>
                    <x-filament::button color="gray" x-show="error" x-on:click="volverAIntentar()" wire:loading.attr="data-cargando">
                        Volver a intentar
                    </x-filament::button>
                    <x-filament::button color="gray" x-on:click="cerrar()" wire:loading.attr="data-cargando">
                        Cerrar
                    </x-filament::button>
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>
