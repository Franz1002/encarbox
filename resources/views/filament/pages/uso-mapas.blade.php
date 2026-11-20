<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
        $n = fn (int $numero): string => number_format($numero, 0, ',', '.');

        $topeCargas = max(1, max($porDia));
        $topeRutas = max(1, max($rutasPorDia));
        $estado = ! $hayClave ? 'sin-clave' : ($cortado ? 'cortado' : ($encendido ? 'encendido' : 'apagado'));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/whatsapp-panel.css') }}">
        <link rel="stylesheet" href="{{ $v('css/uso-mapas.css') }}">
    @endassets

    <div class="wc">
        <div class="wc-meses" role="tablist" aria-label="Mes">
            @foreach (['actual', 'anterior'] as $cual)
                <button type="button" role="tab" wire:click="verMes('{{ $cual }}')"
                    class="wc-mes {{ $mes === $cual ? 'wc-mes--elegido' : '' }}" aria-selected="{{ $mes === $cual ? 'true' : 'false' }}">
                    {{ $nombres[$cual] }}
                </button>
            @endforeach
        </div>

        {{-- Las cargas de Mapbox del mes: es el número que no hay que pasar --}}
        <section class="wc-deuda">
            <p class="wc-deuda__frase">
                {{ $esteMes ? 'En ' . mb_strtolower($nombres['actual']) . ' llevan' : 'En ' . mb_strtolower($nombres['anterior']) . ' usaron' }}
            </p>
            <p class="wc-deuda__monto">{{ $n($cargas) }} <small class="um-de">de {{ $n($gratis) }}</small></p>
            <p class="wc-deuda__bs">cargas del mapa detallado (Mapbox)</p>

            <div class="wc-medidor um-medidor {{ $porcentaje >= 80 ? 'wc-medidor--alto' : '' }}" role="progressbar"
                aria-valuemin="0" aria-valuemax="{{ $gratis }}" aria-valuenow="{{ $cargas }}">
                <span style="width: {{ max($cargas > 0 ? 1 : 0, $porcentaje) }}%"></span>
                <i style="left: {{ round($corte * 100 / $gratis) }}%" title="Aquí el sistema apaga Mapbox solo"></i>
            </div>

            <p class="wc-deuda__detalle">
                @if ($esteMes)
                    Hoy van {{ $n($cargasHoy) }}.
                    @if ($proyeccion !== null && $cargas > 0)
                        A este ritmo terminan el mes con unas <strong>{{ $n($proyeccion) }}</strong>{{ $proyeccion > $corte ? ': se pasarían del corte.' : ', dentro de lo gratis.' }}
                    @endif
                @endif
                Hasta {{ $n($gratis) }} por mes no se paga nada. Al llegar a {{ $n($corte) }} el sistema vuelve solo al mapa propio hasta el mes siguiente.
            </p>
            <p class="wc-deuda__fuente">
                Una carga es cada vez que el mapa de Mapbox se abre en una pantalla. Moverlo, acercarlo, cambiarle el tipo o que se actualice solo no suma.
                Esta cuenta la lleva el sistema; la oficial está en la cuenta de Mapbox.
                <a href="https://account.mapbox.com/" target="_blank" rel="noopener">Ver la cuenta de Mapbox</a>
            </p>
        </section>

        <section class="wc-bloque">
            <h2 class="wc-titulo">Cargas por día</h2>
            @if ($cargas === 0)
                <p class="wc-vacio">{{ $esteMes ? 'Este mes todavía no se abrió el mapa detallado.' : 'Ese mes no se usó el mapa detallado.' }}</p>
            @else
                <div class="wc-dias" role="img" aria-label="Cargas del mapa detallado por día: {{ $cargas }} en el mes.">
                    @foreach ($porDia as $dia => $cantidad)
                        <div class="wc-dia {{ $hoy === $dia ? 'wc-dia--hoy' : '' }}" title="Día {{ $dia }}: {{ $n($cantidad) }} {{ $cantidad === 1 ? 'carga' : 'cargas' }}">
                            <div class="wc-dia__barra">
                                @if ($cantidad > 0) <span class="wc-dia__numero">{{ $cantidad }}</span> @endif
                                <span class="wc-dia__pagadas" style="height: {{ round($cantidad * 100 / $topeCargas, 1) }}%"></span>
                            </div>
                            <span class="wc-dia__dia">{{ $dia === 1 || $dia % 5 === 0 || $hoy === $dia ? $dia : '' }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>

        <div class="wc-dos">
            {{-- El interruptor --}}
            <section class="wc-bloque">
                <h2 class="wc-titulo">Mapa detallado</h2>
                @switch($estado)
                    @case('sin-clave')
                        <p class="um-estado"><span class="wc-estado wc-estado--ojo">Sin configurar</span></p>
                        <p class="wc-nota">Falta poner la clave de Mapbox en el servidor. Mientras tanto se usa el mapa propio de Encarbox.</p>
                        @break
                    @case('cortado')
                        <p class="um-estado"><span class="wc-estado wc-estado--mal">Apagado por el límite</span></p>
                        <p class="wc-nota">Este mes se llegó a {{ $n($corte) }} cargas. El sistema usa el mapa propio y vuelve a Mapbox solo el día 1.</p>
                        @break
                    @case('encendido')
                        <p class="um-estado"><span class="wc-estado wc-estado--bien">Encendido</span></p>
                        <p class="wc-nota">
                            Mapa de domicilios, Mi ruta y Zonas y precios usan Mapbox. Con el botón de capas del mapa cada persona elige
                            el tipo: calles, oscuro o simple. Cambiar entre calles y oscuro no suma cargas; el simple no gasta
                            ninguna.
                        </p>
                        @if ($puedeCambiar)
                            <x-filament::button color="gray" wire:click="encender(false)" wire:confirm="¿Apagar el mapa detallado para todos? Se usará el mapa propio de Encarbox.">Apagar para todos</x-filament::button>
                        @endif
                        @break
                    @default
                        <p class="um-estado"><span class="wc-estado wc-estado--ojo">Apagado</span></p>
                        <p class="wc-nota">Todas las pantallas usan el mapa propio de Encarbox. No se gastan cargas.</p>
                        @if ($puedeCambiar)
                            <x-filament::button wire:click="encender(true)">Encender</x-filament::button>
                        @endif
                @endswitch
            </section>

            {{-- Las rutas por calle --}}
            <section class="wc-bloque">
                <h2 class="wc-titulo">Rutas por calle</h2>
                @if ($rutasActivas)
                    <p class="wc-limite__frase"><strong>{{ $n($rutasHoy) }} de {{ $n($rutasLimite) }}</strong> consultas hoy</p>
                    <div class="wc-medidor {{ $rutasHoy >= $rutasLimite * 0.8 ? 'wc-medidor--alto' : '' }}" role="progressbar"
                        aria-valuemin="0" aria-valuemax="{{ $rutasLimite }}" aria-valuenow="{{ $rutasHoy }}">
                        <span style="width: {{ max($rutasHoy > 0 ? 2 : 0, min(100, round($rutasHoy * 100 / $rutasLimite))) }}%"></span>
                    </div>
                    <p class="wc-nota">
                        Es la distancia por las calles que se usa para sugerir el precio del domicilio (openrouteservice).
                        Son gratis hasta {{ $n($rutasLimite) }} por día y el límite vuelve a cero cada día. En el mes: {{ $n($rutasMes) }}.
                        Si un día se acabaran, el sistema estima la distancia y sigue funcionando.
                    </p>
                @else
                    <p class="wc-vacio">La distancia por calle no está configurada en este sistema: se usa la estimación en línea recta.</p>
                @endif
            </section>
        </div>

        {{-- El giro del mapa: no gasta nada, pero tiene su interruptor por si molesta o falla --}}
        <section class="wc-bloque">
            <h2 class="wc-titulo">Girar el mapa</h2>
            @if ($giro)
                <p class="um-estado"><span class="wc-estado wc-estado--bien">Encendido</span></p>
                <p class="wc-nota">
                    En Mapa de domicilios, Mi ruta y Zonas y precios el mapa se puede girar. No suma cargas de Mapbox.
                </p>
                <ul class="um-lista">
                    <li><strong>En el celular:</strong> con dos dedos, como si giraras una hoja.</li>
                    <li><strong>En la computadora:</strong> con Shift + la rueda del ratón, o arrastrando con el botón derecho.</li>
                    <li><strong>Para volver al norte:</strong> el botón de brújula que aparece en el mapa mientras está girado.</li>
                </ul>
                @if ($puedeCambiar)
                    <x-filament::button color="gray" wire:click="girar(false)" wire:confirm="¿Apagar el giro del mapa para todos? El norte quedará siempre arriba.">Apagar para todos</x-filament::button>
                @endif
            @else
                <p class="um-estado"><span class="wc-estado wc-estado--ojo">Apagado</span></p>
                <p class="wc-nota">El norte queda siempre arriba en todas las pantallas con mapa.</p>
                @if ($puedeCambiar)
                    <x-filament::button wire:click="girar(true)">Encender</x-filament::button>
                @endif
            @endif
        </section>

        @if ($rutasMes > 0)
            <section class="wc-bloque">
                <h2 class="wc-titulo">Rutas por día</h2>
                <div class="wc-dias" role="img" aria-label="Consultas de rutas por día: {{ $rutasMes }} en el mes.">
                    @foreach ($rutasPorDia as $dia => $cantidad)
                        <div class="wc-dia {{ $hoy === $dia ? 'wc-dia--hoy' : '' }}" title="Día {{ $dia }}: {{ $n($cantidad) }} {{ $cantidad === 1 ? 'consulta' : 'consultas' }}">
                            <div class="wc-dia__barra">
                                @if ($cantidad > 0) <span class="wc-dia__numero">{{ $cantidad }}</span> @endif
                                <span class="wc-dia__gratis um-rutas" style="height: {{ round($cantidad * 100 / $topeRutas, 1) }}%"></span>
                            </div>
                            <span class="wc-dia__dia">{{ $dia === 1 || $dia % 5 === 0 || $hoy === $dia ? $dia : '' }}</span>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif
    </div>
</x-filament-panels::page>
