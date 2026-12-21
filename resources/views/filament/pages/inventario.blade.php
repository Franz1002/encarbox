{{-- Casilleros → Inventario (App\Filament\Pages\Inventario, reglas en App\Services\Inventarios). Tres pantallas en una:
     sin inventario (empezar, cuándo se revisó cada fila y los anteriores), con uno sin terminar (los casilleros, el de
     ahora con sus paquetes y la cámara en continuo) y el resumen de uno terminado. Estilos en public/css/inventario.css;
     cada estado dice su palabra o su marca, no solo su color --}}
<x-filament-panels::page>
    {{-- Mirando «Todas» con varias sucursales (V4, parte 4d): cada una tiene su mueble y su inventario --}}
    @if ($sinOficina ?? false)
        <p>Cada sucursal tiene su propio mueble y su propio inventario. Elige arriba, al lado del buscador, la sucursal que quieres ver.</p>
    @else
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
        $marcas = ['ok' => '✓', 'otro' => '!', 'corregido' => '✓', 'revisar' => '?', 'falta' => '', 'movido' => '→'];
        $etiquetas = ['ok' => 'Bien', 'otro' => 'En otro casillero', 'corregido' => 'Corregido', 'revisar' => 'Para revisar', 'falta' => 'Falta escanear', 'movido' => 'En otro casillero'];
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/escanear-talon.css') }}">
        <link rel="stylesheet" href="{{ $v('css/inventario.css') }}">
        <script src="{{ $v('js/escanear-talon.js') }}"></script>
    @endassets

    <div class="inv">
        {{-- ── El resumen de uno terminado ── --}}
        @if ($mirando)
            @php $r = $mirando['resumen']; $c = $r['cuentas']; @endphp

            <div>
                <button type="button" class="inv-volver" wire:click="volver">← Volver</button>
                <p class="inv-sub">{{ $mirando['que'] }} · {{ $mirando['cuando'] }} · {{ $mirando['quien'] }}</p>
            </div>

            <div class="inv-tarjeta">
                <div class="inv-cuentas">
                    <div class="inv-cuenta inv-cuenta--ok"><strong>{{ $c['encontrados'] ?? 0 }}</strong><span>en su lugar</span></div>
                    <div class="inv-cuenta inv-cuenta--otro"><strong>{{ $c['otro'] ?? 0 }}</strong><span>en otro casillero</span></div>
                    <div class="inv-cuenta inv-cuenta--falta"><strong>{{ $c['falta'] ?? 0 }}</strong><span>{{ ($c['falta'] ?? 0) === 1 ? 'falta' : 'faltan' }}</span></div>
                    <div class="inv-cuenta inv-cuenta--revisar"><strong>{{ $c['revisar'] ?? 0 }}</strong><span>para revisar</span></div>
                </div>
                <p class="inv-nota">El sistema esperaba {{ $r['esperados'] }} {{ $r['esperados'] === 1 ? 'paquete' : 'paquetes' }} en lo que se revisó. Lo que iba en ruta no se cuenta.</p>
            </div>

            @if ($r['falta'] !== [])
                <section class="inv-tarjeta">
                    <h2 class="inv-h2">Falta</h2>
                    <p class="inv-nota">El sistema dice que están en la oficina, pero no se escanearon. Búscalos; si no aparecen, anota una incidencia.</p>
                    <ul class="inv-lista">
                        @foreach ($r['falta'] as $f)
                            <li class="inv-item inv-item--falta" wire:key="falta-{{ $f['id'] }}">
                                <span class="inv-marca" aria-hidden="true">✗</span>
                                <div class="inv-item__texto">
                                    <p class="inv-item__titulo">{{ $f['titulo'] }}</p>
                                    <p class="inv-item__detalle">{{ $f['detalle'] }}</p>
                                    @if ($f['existe'])
                                        <div class="inv-item__botones">
                                            <x-filament::button size="sm" color="gray" tag="a" :href="$verPaquete($f['codigo'])">Ver el paquete</x-filament::button>
                                            @if ($puedeAnotar)
                                                <x-filament::button size="sm" color="warning" wire:click="mountAction('anotarIncidencia', { paquete: {{ $f['id'] }} })">Anotar incidencia</x-filament::button>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($r['otro'] !== [])
                <section class="inv-tarjeta">
                    <h2 class="inv-h2">En otro casillero</h2>
                    <ul class="inv-lista">
                        @foreach ($r['otro'] as $o)
                            <li class="inv-item {{ $o['corregido'] ? 'inv-item--corregido' : 'inv-item--otro' }}" wire:key="otro-{{ $o['lectura'] }}">
                                <span class="inv-marca" aria-hidden="true">{{ $o['corregido'] ? '✓' : '!' }}</span>
                                <div class="inv-item__texto">
                                    <p class="inv-item__titulo">{{ $o['titulo'] }} <span class="inv-pastilla">{{ $o['corregido'] ? 'Corregido' : 'Sin corregir' }}</span></p>
                                    <p class="inv-item__detalle">{{ $o['detalle'] }}</p>
                                    @if ($o['puede_pasar'])
                                        <div class="inv-item__botones">
                                            <x-filament::button size="sm" wire:click="mountAction('pasar', { lectura: {{ $o['lectura'] }} })">Pasar a {{ $o['casillero'] }}</x-filament::button>
                                        </div>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($r['revisar'] !== [])
                <section class="inv-tarjeta">
                    <h2 class="inv-h2">Para revisar</h2>
                    <ul class="inv-lista">
                        @foreach ($r['revisar'] as $i => $x)
                            <li class="inv-item inv-item--revisar" wire:key="revisar-{{ $i }}">
                                <span class="inv-marca" aria-hidden="true">?</span>
                                <div class="inv-item__texto">
                                    <p class="inv-item__titulo">{{ $x['titulo'] }}</p>
                                    <p class="inv-item__detalle">{{ $x['detalle'] }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($r['sin_revisar'] !== [])
                <section class="inv-tarjeta">
                    <h2 class="inv-h2">Sin revisar</h2>
                    @php
                        $sinRevisar = collect($r['sin_revisar'])
                            ->map(fn (int $cuantos, string $codigo): string => ($codigo === '' ? 'sin casillero del mueble' : $codigo) . ' (' . $cuantos . ' ' . ($cuantos === 1 ? 'paquete' : 'paquetes') . ')')
                            ->values()
                            ->all();
                    @endphp
                    <p class="inv-nota">No se revisó {{ \App\Services\Casilleros::enLista($sinRevisar) }}: lo de ahí no se cuenta como que falta.</p>
                </section>
            @endif

            @if ($r['falta'] === [] && $r['otro'] === [] && $r['revisar'] === [])
                <p class="inv-todo-bien">Todo en su lugar.</p>
            @endif

        {{-- ── Uno sin terminar ── --}}
        @elseif ($abierto)
            @php
                $actual = $estado['actual'];
                $porcentaje = $estado['esperados'] > 0 ? min(100, round($estado['encontrados'] * 100 / $estado['esperados'])) : 100;
                $grupoActual = $actual ? \App\Services\Inventarios::grupo($actual) : null;
                $hayGrupos = count($estado['filas']) > 1;
                $configEscaner = \Illuminate\Support\Js::from([
                    'biblioteca' => $v('vendor/qr-scanner/qr-scanner.min.js'),
                    'continuo' => true,
                    'metodo' => 'escaneado',
                    'listo' => 'listo',
                ]);
            @endphp

            <p class="inv-sub">{{ $empezado }}</p>

            {{-- wire:key con la fila de ahora: al pasar a otra fila («Listo con B7 · seguir con C1») se abre esa --}}
            <div class="inv-tarjeta" x-data="{ grupo: @js($grupoActual) }" wire:key="progreso-{{ $grupoActual }}">
                <div class="inv-progreso__texto">
                    <span><strong>{{ $estado['encontrados'] }}</strong> de {{ $estado['esperados'] }} encontrados</span>
                    @if ($estado['leidos'] > 0)
                        <span>{{ $estado['leidos'] }} {{ $estado['leidos'] === 1 ? 'escaneado' : 'escaneados' }}</span>
                    @endif
                </div>
                <div class="inv-progreso" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $porcentaje }}" aria-label="Encontrados">
                    <span style="width: {{ $porcentaje }}%"></span>
                </div>

                @if ($estado['casilleros'] !== [])
                    @if ($hayGrupos)
                        <div class="inv-grupos" role="tablist" aria-label="Filas">
                            @foreach ($estado['filas'] as $grupo => $codigos)
                                <button type="button" role="tab" class="inv-grupo" x-bind:aria-selected="grupo === @js((string) $grupo)" x-on:click="grupo = @js((string) $grupo)">{{ $grupo }}</button>
                            @endforeach
                        </div>
                    @endif

                    @foreach ($estado['filas'] as $grupo => $codigos)
                        <div class="inv-casilleros" @if ($hayGrupos) x-show="grupo === @js((string) $grupo)" @endif wire:key="grupo-{{ $grupo }}">
                            @foreach ($codigos as $codigo)
                                @php $cas = $estado['casilleros'][$codigo]; @endphp
                                <button
                                    type="button"
                                    class="inv-cas inv-cas--{{ $cas['como'] }}"
                                    wire:click="irA({{ \Illuminate\Support\Js::from($codigo) }})"
                                    @if ($cas['como'] === 'ahora') aria-current="true" @endif
                                    wire:key="cas-{{ $codigo }}"
                                >
                                    {{ $codigo }}
                                    <small>
                                        @switch($cas['como'])
                                            @case('falta') falta {{ $cas['faltan'] }} @break
                                            @case('aviso') revisar @break
                                            @case('bien') listo @break
                                            @default {{ $cas['esperados'] === 0 ? '—' : $cas['encontrados'] . '/' . $cas['esperados'] }}
                                        @endswitch
                                    </small>
                                </button>
                            @endforeach
                        </div>
                    @endforeach

                    @if ($estado['fuera'] > 0)
                        <p class="inv-nota">
                            Además, {{ $estado['fuera'] }} {{ $estado['fuera'] === 1 ? 'paquete no tiene' : 'paquetes no tienen' }} un casillero del mueble:
                            cuando lo escanees donde esté, pásalo a ese casillero.
                        </p>
                    @endif
                @endif
            </div>

            <div class="inv-tarjeta">
                <div class="inv-titulo-cas">
                    <h2 class="inv-h2">{{ $actual ? 'Casillero ' . $actual : 'Toda la oficina' }}</h2>
                    @if ($actual)
                        @php $cas = $estado['casilleros'][$actual]; @endphp
                        <span>{{ $cas['esperados'] === 0 ? 'El sistema no espera nada aquí' : 'El sistema espera ' . $cas['esperados'] }}</span>
                    @endif
                </div>

                <x-filament::button
                    size="lg"
                    icon="heroicon-o-qr-code"
                    class="inv-escanear"
                    x-on:click="$dispatch('eb-escanear', {{ \Illuminate\Support\Js::from($contexto) }})"
                >
                    Escanear talones
                </x-filament::button>
                <p class="inv-nota inv-nota--centro">La cámara queda abierta: escanea uno detrás de otro.</p>

                {{-- Lo escrito a mano o por un lector USB con la cámara cerrada. data-eb-buscador: al cerrar la cámara
                     en la computadora, el foco vuelve aquí (escanear-talon.js), donde escribe el lector --}}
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
                    <x-filament::button type="submit" color="gray">Anotar</x-filament::button>
                </form>

                @if ($ultima)
                    <p class="inv-ultima inv-ultima--{{ $ultima['resultado'] }}" role="status">{{ $ultima['mensaje'] }}</p>
                @endif

                @if ($estado['items'] === [])
                    <p class="inv-nota">{{ $actual ? 'Nada escaneado aquí todavía.' : 'Todavía no escaneaste nada.' }}</p>
                @else
                    <ul class="inv-lista">
                        @foreach ($estado['items'] as $item)
                            <li class="inv-item inv-item--{{ $item['tipo'] }}" wire:key="item-{{ $item['clave'] }}">
                                <span class="inv-marca" aria-hidden="true">{{ $marcas[$item['tipo']] ?? '' }}</span>
                                <div class="inv-item__texto">
                                    <p class="inv-item__titulo">{{ $item['titulo'] }}<span class="sr-only"> · {{ $etiquetas[$item['tipo']] ?? '' }}</span></p>
                                    @if ($item['detalle'] !== '')
                                        <p class="inv-item__detalle">{{ $item['detalle'] }}</p>
                                    @endif
                                    @if ($item['tipo'] === 'otro' && $item['casillero_ok'])
                                        <div class="inv-item__botones">
                                            <x-filament::button size="sm" wire:click="mountAction('pasar', { lectura: {{ $item['lectura'] }} })">Pasar a {{ $item['casillero_ok'] }}</x-filament::button>
                                        </div>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($actual && $abierto->alcance !== \App\Services\Inventarios::CASILLERO)
                    <x-filament::button color="gray" class="inv-siguiente" wire:click="listo">
                        {{ $estado['siguiente'] ? 'Listo con ' . $actual . ' · seguir con ' . $estado['siguiente'] : 'Listo con ' . $actual }}
                    </x-filament::button>
                @endif
                @if ($estado['sin_revisar'] === [] || ! $actual)
                    <p class="inv-nota inv-nota--centro">Cuando termines, toca «Terminar», arriba.</p>
                @endif
            </div>

            {{-- La ventana de la cámara, en continuo (public/js/escanear-talon.js). wire:ignore: Livewire no la toca al
                 dibujar de nuevo la página con cada talón, así la cámara no se corta --}}
            <div
                wire:ignore
                x-data="escanearTalon({{ $configEscaner }})"
                x-on:eb-escanear.window="abrir($event.detail)"
                x-on:keydown.escape.window="abierto && cerrar()"
                x-on:keydown.window="abierto && tecla($event)"
            >
                <div class="ebe" x-show="abierto" x-cloak x-on:click.self="cerrar()">
                    <div class="ebe-caja" role="dialog" aria-modal="true" aria-labelledby="ebe-titulo" tabindex="-1" x-ref="caja">
                        <div class="ebe-cabecera">
                            <p id="ebe-titulo" class="ebe-titulo">
                                <span x-text="contexto && contexto.casillero ? 'Casillero ' + contexto.casillero : 'Escanear talones'"></span>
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
                            {{-- En los atributos de un componente no se puede usar la directiva js de Blade (mira CLAUDE.md): por eso el if --}}
                            @if ($abierto->alcance !== \App\Services\Inventarios::CASILLERO)
                                <x-filament::button
                                    color="gray"
                                    x-show="contexto && contexto.casillero && ! error"
                                    x-bind:disabled="ocupado || estado === 'buscando'"
                                    x-on:click="seguir()"
                                    wire:loading.attr="data-cargando"
                                    class="inv-ebe-seguir"
                                >
                                    <span x-text="contexto && contexto.siguiente ? 'Listo · seguir con ' + contexto.siguiente : 'Listo con ' + (contexto ? contexto.casillero : '')"></span>
                                </x-filament::button>
                            @endif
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

        {{-- ── Sin inventario ── --}}
        @else
            <div class="inv-tarjeta inv-intro">
                <p class="inv-intro__titulo">Revisa que cada paquete esté donde dice el sistema</p>
                <p>
                    @if ($armados)
                        Elige qué revisas (toda la oficina, una fila o un casillero). Te paras frente a cada casillero y
                        escaneas los talones de lo que hay ahí, uno detrás de otro. El sistema te dice en el momento qué
                        está bien, qué está en otro casillero y qué falta.
                    @else
                        Escanea el talón de cada paquete que está en la oficina, uno detrás de otro. Al terminar, el sistema
                        te dice qué falta y qué no debería estar ahí.
                    @endif
                    Nada cambia sin que lo confirmes.
                </p>
                <div>
                    <x-filament::button icon="heroicon-o-qr-code" wire:click="mountAction('empezar')">Empezar inventario</x-filament::button>
                </div>
            </div>

            @if ($porFila !== [])
                <section class="inv-tarjeta">
                    <h2 class="inv-h2">Última vez que se revisó</h2>
                    <ul class="inv-filas">
                        @foreach ($porFila as $fila => $cuando)
                            <li><span>{{ strlen((string) $fila) <= 2 ? 'Fila ' . $fila : $fila }}</span><strong @class(['inv-nunca' => $cuando === 'nunca'])>{{ $cuando }}</strong></li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($ultimos !== [])
                <section class="inv-tarjeta">
                    <h2 class="inv-h2">Inventarios anteriores</h2>
                    <ul class="inv-lista">
                        @foreach ($ultimos as $u)
                            <li class="inv-anterior" wire:key="anterior-{{ $u['id'] }}">
                                <button type="button" wire:click="$set('ver', {{ $u['id'] }})">
                                    <span class="inv-item__titulo">{{ $u['que'] }} · {{ $u['quien'] }}</span>
                                    <span class="inv-item__detalle">{{ $u['cuando'] }}</span>
                                    <span class="inv-anterior__cuentas">
                                        {{ $u['cuentas']['encontrados'] ?? 0 }} en su lugar
                                        @if (($u['cuentas']['otro'] ?? 0) > 0) · {{ $u['cuentas']['otro'] }} en otro casillero @endif
                                        @if (($u['cuentas']['falta'] ?? 0) > 0) · <span class="inv-rojo">{{ $u['cuentas']['falta'] }} {{ $u['cuentas']['falta'] === 1 ? 'falta' : 'faltan' }}</span> @endif
                                        @if (($u['cuentas']['revisar'] ?? 0) > 0) · {{ $u['cuentas']['revisar'] }} para revisar @endif
                                    </span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        @endif
    </div>
    @endif
</x-filament-panels::page>
