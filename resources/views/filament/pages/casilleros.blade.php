{{-- "Casilleros" (App\Filament\Pages\Casilleros): el mueble como está en la pared, con lo que ocupa cada casillero.
     En el celular, una fila a la vez (los botones A, B, C… de arriba). Los colores son del panel (--eb-…) y cada
     casillero dice su estado en una palabra: el color solo no alcanza. Estilos en public/css/casilleros.css --}}
<x-filament-panels::page>
    {{-- Mirando «Todas» con varias sucursales (V4, parte 4d): cada una tiene su mueble y su inventario --}}
    @if ($sinOficina ?? false)
        <p>Cada sucursal tiene su propio mueble y su propio inventario. Elige arriba, al lado del buscador, la sucursal que quieres ver.</p>
    @else
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
        $n = fn (int $numero): string => number_format($numero, 0, ',', '.');
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/casilleros.css') }}">
    @endassets

    <div class="cs">
        @if (! $armados)
            <div class="cs-vacio">
                <p class="cs-vacio__titulo">Todavía no se armó el mueble</p>
                <p>
                    Cuando esté armado, al registrar un paquete el sistema elige su casillero solo: junto a otro paquete
                    del mismo destinatario, con el resto del recibo o el primero con lugar. Hasta entonces, el casillero
                    se escribe a mano, como siempre.
                </p>
                <p>
                    @if ($puedeArmar)
                        Primero imprime las etiquetas («Etiquetas», arriba: salen en hoja carta, para recortar) y pégalas en
                        el mueble. Después ármalo con «Armar los casilleros».
                    @else
                        Lo arma un administrador, con las etiquetas ya pegadas.
                    @endif
                </p>
            </div>
        @else
            <p class="cs-resumen">
                <span><strong>{{ $n($resumen['conLugar']) }}</strong> {{ $resumen['conLugar'] === 1 ? 'casillero con lugar' : 'casilleros con lugar' }}</span>
                <span><strong>{{ $n($resumen['libres']) }}</strong> lugares libres de {{ $n($resumen['lugares']) }}</span>
                @if ($resumen['aMano'] > 0)
                    <span>{{ $resumen['aMano'] }} {{ $resumen['aMano'] === 1 ? 'lleno a mano' : 'llenos a mano' }}</span>
                @endif
                @if ($resumen['enRuta'] > 0)
                    <span>{{ $resumen['enRuta'] }} en ruta</span>
                @endif
                @if ($resumen['porLlegar'] > 0)
                    <span>{{ $resumen['porLlegar'] }} por llegar</span>
                @endif
                @if ($resumen['sinUsar'] > 0)
                    <span>{{ $resumen['sinUsar'] }} sin usar</span>
                @endif
            </p>

            <div class="cs-buscar">
                <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                    <x-filament::input
                        type="search"
                        wire:model.live.debounce.400ms="buscar"
                        placeholder="Buscar: paquete, talón (#1024), nombre o casillero"
                        aria-label="Buscar un paquete en los casilleros"
                    />
                </x-filament::input.wrapper>

                @if (mb_strlen(trim($buscar)) >= 2)
                    @if ($encontrados === [])
                        <p class="cs-buscar__nada">No hay nada esperando con «{{ $buscar }}».</p>
                    @else
                        <ul class="cs-buscar__lista">
                            @foreach ($encontrados as $e)
                                <li>
                                    @if ($e['casillero'])
                                        <button type="button" class="cs-buscar__fila" wire:click="mountAction('verCasillero', { codigo: @js($e['casillero']) })">
                                            <span class="cs-talon">{{ $e['talon'] }}</span>
                                            <span>{{ $e['codigo'] }} · {{ $e['nombre'] }}</span>
                                            <strong>→ {{ $e['casillero'] }}</strong>
                                        </button>
                                    @else
                                        {{-- Con un casillero escrito a mano que no es del mueble (o sin casillero): se pasa a uno de verdad --}}
                                        <span class="cs-buscar__fila">
                                            <span class="cs-talon">{{ $e['talon'] }}</span>
                                            <span>{{ $e['codigo'] }} · {{ $e['nombre'] }}</span>
                                            <strong>{{ $e['escrito'] ? 'fuera de los casilleros: «' . $e['escrito'] . '»' : 'sin casillero' }}</strong>
                                            <x-filament::link tag="button" size="sm" wire:click="mountAction('cambiarCasillero', { paquete: {{ (int) $e['id'] }} })">
                                                Cambiar casillero
                                            </x-filament::link>
                                        </span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endif
            </div>

            {{-- Con otra búsqueda el bloque se arma de nuevo (wire:key) y abre en la fila de lo encontrado --}}
            <div class="cs-mueble" wire:key="mueble-{{ md5($buscar) }}" x-data="{ fila: @js($filaInicial) }">
                {{-- En el celular el mueble entero no entra: una fila a la vez --}}
                <div class="cs-filas" role="tablist" aria-label="Fila del mueble">
                    @foreach (array_keys($filas) as $letra)
                        <button type="button" role="tab" class="cs-filas__boton"
                            x-on:click="fila = @js($letra)"
                            x-bind:aria-selected="fila === @js($letra) ? 'true' : 'false'"
                            x-bind:class="{ 'cs-filas__boton--elegida': fila === @js($letra) }">
                            {{ $letra }}
                            @if (in_array($letra, $filasEncontradas, true))
                                <span class="cs-filas__punto" aria-hidden="true"></span>
                                <span class="sr-only">(aquí está lo que buscaste)</span>
                            @endif
                        </button>
                    @endforeach
                </div>

                @foreach ($filas as $letra => $casilleros)
                    <div class="cs-fila" x-bind:class="{ 'cs-fila--elegida': fila === @js($letra) }" style="--cs-columnas: {{ count($casilleros) }}">
                        <span class="cs-fila__letra" aria-hidden="true">{{ $letra }}</span>
                        <div class="cs-fila__casilleros">
                            @foreach ($casilleros as $c)
                                <button type="button"
                                    class="cs-c cs-c--{{ $c['clase'] }} {{ in_array($c['codigo'], $resaltados, true) ? 'cs-c--encontrado' : '' }}"
                                    wire:click="mountAction('verCasillero', { codigo: @js($c['codigo']) })"
                                    aria-label="{{ $c['codigo'] }}: {{ $c['usados'] }} de {{ $c['capacidad'] }} lugares, {{ $c['palabra'] }}{{ count($c['en_ruta']) > 0 ? ', ' . count($c['en_ruta']) . ' en ruta' : '' }}{{ count($c['por_llegar']) > 0 ? ', ' . count($c['por_llegar']) . ' por llegar' : '' }}">
                                    <span class="cs-c__codigo">{{ $c['codigo'] }}</span>
                                    <span class="cs-c__cuenta">{{ $c['usados'] }}/{{ $c['capacidad'] }}</span>
                                    <span class="cs-c__estado">
                                        @if ($c['marcado'])
                                            <x-filament::icon icon="heroicon-m-lock-closed" class="cs-c__candado" />
                                        @endif
                                        {{ $c['palabra'] }}
                                    </span>
                                    @if (count($c['en_ruta']) > 0)
                                        <span class="cs-c__ruta">{{ count($c['en_ruta']) }} en ruta</span>
                                    @endif
                                    @if (count($c['por_llegar']) > 0)
                                        <span class="cs-c__ruta">{{ count($c['por_llegar']) }} por llegar</span>
                                    @endif
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>

            <section class="cs-seccion">
                <h3 class="cs-seccion__titulo">Otros lugares</h3>
                <p class="cs-ayuda">Para lo que no entra en ningún casillero: no tienen límite.</p>
                <div class="cs-otros">
                    @foreach ($otros as $o)
                        <button type="button"
                            class="cs-otro {{ in_array($o['codigo'], $resaltados, true) ? 'cs-c--encontrado' : '' }} {{ $o['activo'] ? '' : 'cs-otro--sin-usar' }}"
                            wire:click="mountAction('verCasillero', { codigo: @js($o['codigo']) })">
                            <strong>{{ $o['codigo'] }}</strong>
                            <span>{{ count($o['paquetes']) === 1 ? '1 paquete' : count($o['paquetes']) . ' paquetes' }}{{ $o['activo'] ? '' : ' · sin usar' }}</span>
                        </button>
                    @endforeach
                </div>
            </section>

            @if ($fuera->isNotEmpty())
                <section class="cs-seccion">
                    <h3 class="cs-seccion__titulo">Fuera de los casilleros</h3>
                    <p class="cs-ayuda">Esperan con un casillero escrito a mano que no es del mueble: pásalos a uno de verdad.</p>
                    <ul class="cs-fuera">
                        @foreach ($fuera as $p)
                            <li>
                                <span><span class="cs-talon">#{{ str_pad((string) $p->id, 4, '0', STR_PAD_LEFT) }}</span> {{ $p->codigo }} · {{ \App\Filament\Pages\Casilleros::nombreCorto((string) $p->destinatario_nombre) }} · «{{ $p->ubicacion }}»</span>
                                <x-filament::link tag="button" wire:click="mountAction('cambiarCasillero', { paquete: {{ (int) $p->id }} })">
                                    Cambiar casillero
                                </x-filament::link>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <section class="cs-seccion cs-como">
                <h3 class="cs-seccion__titulo">Cómo se llena</h3>
                <p>Cada casillero tiene {{ $config['lugares'] === 1 ? '1 lugar' : $config['lugares'] . ' lugares' }}. {{ $tarifas }}.</p>
                <p>
                    Primero, junto a otro paquete del mismo destinatario; si no, con el resto del recibo; si no, el
                    primero con lugar: filas {{ implode(', ', $config['orden_filas']) }},
                    desde {{ $config['columnas_desde'] === 'fin' ? 'la última columna' : 'la columna 1' }}.
                    @if ($primerOtro)
                        Lo que no entra en ninguno va a {{ $primerOtro }}{{ count($otros) > 1 ? '; los otros lugares se eligen en la lista al registrar' : '' }}.
                    @endif
                </p>
                <p>
                    Casillero automático al registrar: <strong>{{ $config['encendido'] ? 'encendido' : 'apagado' }}</strong>.
                    @if (! $puedeArmar)
                        Lo cambia un administrador.
                    @endif
                </p>
            </section>
        @endif
    </div>
    @endif
</x-filament-panels::page>
