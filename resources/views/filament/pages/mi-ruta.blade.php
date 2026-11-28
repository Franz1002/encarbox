<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('vendor/leaflet/leaflet.css') }}">
        <link rel="stylesheet" href="{{ $v('css/mapa-encarbox.css') }}">
        <link rel="stylesheet" href="{{ $v('css/mapa-domicilios.css') }}">
        <link rel="stylesheet" href="{{ $v('css/mi-ruta.css') }}">
        <script src="{{ $v('vendor/leaflet/leaflet.js') }}"></script>
        {{-- El giro del mapa (se apaga en "Uso de mapas"). Tiene que cargar después de Leaflet y antes del mapa --}}
        @if (\App\Services\UsoMapas::giroActivo())
            <script src="{{ $v('vendor/leaflet-rotate/leaflet-rotate-src.js') }}"></script>
        @endif
        <script src="{{ $v('js/mapa-encarbox.js') }}"></script>
        <script src="{{ $v('js/mi-ruta.js') }}"></script>
    @endassets

    {{-- "yo": el usuario que inició sesión, para pedir su lista para firmar --}}
    <div class="mr" wire:ignore x-data="miRuta(@js($config + ['yo' => auth()->id()]))">
        {{-- El día que se mira. Hoy es para trabajar; mañana u otra fecha, para prepararse --}}
        <div class="me-dom-dia mr-dia">
            <x-filament::button color="gray" x-on:click="fecha = hoy" x-bind:class="{ 'mr-dia-elegido': esHoy }">Hoy</x-filament::button>
            <x-filament::button color="gray" x-on:click="fecha = siguiente" x-bind:class="{ 'mr-dia-elegido': fecha === siguiente }">
                <span x-text="botonSiguiente"></span>
            </x-filament::button>
            <x-filament::input.wrapper class="me-dom-fecha">
                <x-filament::input type="date" x-model="fecha" aria-label="Otro día" />
            </x-filament::input.wrapper>
        </div>

        {{-- Resumen del día y botones principales --}}
        <div class="mr-cabecera">
            <div class="mr-titulos">
                <p class="me-dom-titulo" x-text="titulo"></p>
                <p class="mr-resumen" x-show="resumenRuta" x-text="resumenRuta"></p>
            </div>
            <div class="mr-botones-cab">
                <x-filament::button size="lg" icon="heroicon-m-truck" x-show="porSalir > 0" x-on:click="salir()" x-bind:disabled="saliendo">
                    <span x-text="'Salir a ruta (' + porSalir + ')'"></span>
                </x-filament::button>
                <x-filament::button size="lg" color="gray" icon="heroicon-m-arrows-pointing-out" x-show="ruta.length || hechos.length" x-on:click="abrirMapa()">
                    Ver mapa
                </x-filament::button>
            </div>
        </div>

        {{-- De qué casilleros sacar lo que se lleva hoy, antes de salir (casilleros, 19 de noviembre) --}}
        <p class="mr-sacalos" x-show="porSalir > 0 && sacalos" x-cloak>
            <strong>Sácalos de:</strong>
            <span x-text="sacalos"></span>
        </p>

        {{-- Ubicación en vivo: mientras tengo paquetes en ruta, la oficina ve en el mapa por dónde voy (se manda desde
             cualquier pantalla de la app). Dice si se está compartiendo y, si algo falta (el permiso, la señal), qué hacer --}}
        <div class="mr-ubic" x-show="enRuta && avisoUbicacion.titulo" x-cloak :class="'mr-ubic-' + ubicacion" role="status">
            <span class="mr-ubic-punto" aria-hidden="true"></span>
            <div class="mr-ubic-texto">
                <p class="mr-ubic-titulo" x-text="avisoUbicacion.titulo"></p>
                <p x-show="avisoUbicacion.detalle" x-text="avisoUbicacion.detalle"></p>
            </div>
            <x-filament::button size="sm" icon="heroicon-m-map-pin" x-show="ubicacion === 'pedir'" x-on:click="compartir()">
                Compartir mi ubicación
            </x-filament::button>
            {{-- Con la pantalla apagada el celular deja de mandar la ubicación: esto la mantiene encendida mientras dure la ruta --}}
            <button type="button" class="mr-ubic-pantalla" role="switch" x-show="ubicacion === 'activa' && puedePantalla" x-bind:aria-checked="pantallaEncendida ? 'true' : 'false'" x-on:click="cambiarPantalla()">
                <span class="mr-ubic-interruptor" aria-hidden="true"></span>
                <span>Pantalla siempre encendida</span>
            </button>
        </div>

        <p class="mr-nota" x-show="! esHoy" x-cloak>
            Estás mirando otro día: sirve para prepararte y sacar tu lista para firmar. Para salir a ruta y entregar, vuelve a Hoy.
        </p>

        {{-- Mapa: pequeño en la página o a pantalla completa --}}
        <div class="mr-mapa" :class="{ 'mr-pantalla': pantalla }">
            <div x-ref="mapa" class="mapa-encarbox"></div>

            <div class="mr-barra" x-show="pantalla" x-cloak>
                <button type="button" class="mr-salir" x-on:click="cerrarMapa()" aria-label="Volver a la lista">
                    <span aria-hidden="true">←</span> Lista
                </button>
                <span class="mr-barra-texto" x-text="ruta.length === 0 ? 'Ruta terminada' : (ruta.length === 1 ? 'Falta 1 parada' : 'Faltan ' + ruta.length + ' paradas')"></span>
                {{-- Con el mapa grande no se ve el aviso de la ubicación: esto lleva de vuelta a la lista, donde dice qué hacer --}}
                <button type="button" class="mr-ubic-pastilla" x-show="ubicacionFalta" x-on:click="cerrarMapa()">Sin ubicación</button>
            </div>

            <div class="mr-hoja" x-show="pantalla && actual" x-cloak x-ref="hoja">
                <template x-if="actual">
                    <div class="mr-parada" :style="'--c:' + estado(actual).color">
                        <div class="me-dom-cab">
                            <span class="me-dom-num" :class="{ recojo: actual.tipo === 'recojo' }" x-show="actual.parada" x-text="actual.parada"></span>
                            <span class="mr-parada-titulo" x-text="actual.parada ? 'Parada ' + actual.parada + ' de ' + ruta.length : actual.codigo"></span>
                            <span class="me-dom-estado" :class="{ hueco: estado(actual).hueco }" x-text="estado(actual).etiqueta"></span>
                        </div>
                        <div class="mr-nombre" x-text="actual.nombre"></div>
                        <div class="mr-dir" x-show="actual.direccion" x-text="actual.direccion"></div>
                        <div class="me-dom-casillero" x-show="casilleroDe(actual)" x-text="casilleroDe(actual)"></div>
                        <div class="me-dom-meta" x-text="detalle(actual)"></div>
                        {{-- El cliente pidió recogerlo en la oficina con el paquete ya en camino (DevolucionDomicilio::aviso) --}}
                        <div class="me-dom-pide-oficina" x-show="actual.aviso_cliente" x-text="actual.aviso_cliente"></div>
                        {{-- Un recojo: la nota de quien lo programó en Vendedores --}}
                        <div class="me-dom-recojo-nota" x-show="actual.nota" x-text="actual.nota"></div>

                        {{-- Se entrega solo mirando hoy: otro día es para prepararse --}}
                        <div class="me-dom-botones" x-show="esHoy && ! confirmarNoEstaba && (actual.entregar || actual.no_estaba)">
                            <x-filament::button tag="a" size="lg" color="success" icon="heroicon-m-check-circle" x-show="actual.entregar" x-bind:href="actual.entregar">
                                <span x-text="actual.entregar_texto || 'Entregar'">Entregar</span>
                            </x-filament::button>
                            <x-filament::button size="lg" color="danger" outlined icon="heroicon-m-x-circle" x-show="actual.no_estaba" x-on:click="confirmarNoEstaba = true">
                                No estaba
                            </x-filament::button>
                        </div>

                        <div class="me-dom-confirmar" x-show="confirmarNoEstaba">
                            <p>¿El cliente no estaba? No hay segundo intento: el paquete vuelve a la oficina.</p>
                            <div class="me-dom-botones">
                                <x-filament::button color="danger" x-on:click="marcarNoEstaba(actual.id)">Sí, no estaba</x-filament::button>
                                <x-filament::button color="gray" x-on:click="confirmarNoEstaba = false">Cancelar</x-filament::button>
                            </div>
                        </div>

                        {{-- Un recojo de un vendedor: "Recogido", con un "Sí" antes, porque no se deshace. También mirando otro
                             día: si pasó antes a recogerlo, lo marca ahí --}}
                        <div class="me-dom-botones" x-show="actual.recoger && confirmarRecogido !== actual.id">
                            <x-filament::button size="lg" color="success" icon="heroicon-m-check-circle" x-on:click="confirmarRecogido = actual.id">
                                Recogido
                            </x-filament::button>
                        </div>

                        <div class="me-dom-confirmar positivo" x-show="confirmarRecogido === actual.id">
                            <p x-text="'¿Ya recogiste los paquetes de ' + actual.nombre + '?'"></p>
                            <div class="me-dom-botones">
                                <x-filament::button color="success" x-on:click="marcarRecogido(actual.id)">Sí, ya los recogí</x-filament::button>
                                <x-filament::button color="gray" x-on:click="confirmarRecogido = null">Cancelar</x-filament::button>
                            </div>
                        </div>

                        <div class="mr-contacto">
                            {{-- Los enlaces que salen del sistema (Google Maps, WhatsApp) abren en otra pestaña. El enlace lo pone Alpine,
                                 y el botón de Filament solo escribe target="_blank" si lo recibe desde PHP: por eso el target también va
                                 con x-bind. Sin eso, en la computadora reemplazaban el panel --}}
                            <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-map" rel="noopener" x-show="actual.llegar" x-bind:href="actual.llegar" x-bind:target="'_blank'">
                                Cómo llegar
                            </x-filament::button>
                            <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-phone" x-show="actual.llamar" x-bind:href="actual.llamar">
                                Llamar
                            </x-filament::button>
                            <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-chat-bubble-left-right" rel="noopener" x-show="actual.whatsapp" x-bind:href="actual.whatsapp" x-bind:target="'_blank'">
                                WhatsApp
                            </x-filament::button>
                            {{-- Un problema con el paquete (llegó dañado, abierto…): lo ve la oficina en Incidencias. También ya entregado --}}
                            <x-filament::button size="sm" color="gray" icon="heroicon-m-exclamation-triangle" x-show="actual.incidencia" x-on:click="$wire.mountAction('anotarIncidencia', { paquete: actual.id })">
                                Anotar incidencia
                            </x-filament::button>
                        </div>

                        <div class="mr-nav" x-show="actual.parada">
                            <button type="button" x-on:click="mover(-1)" x-bind:disabled="indice <= 0">‹ Anterior</button>
                            <span x-text="(indice + 1) + ' / ' + ruta.length"></span>
                            <button type="button" x-on:click="mover(1)" x-bind:disabled="indice >= ruta.length - 1">Siguiente ›</button>
                        </div>
                    </div>
                </template>
            </div>
        </div>

        {{-- Lista del día --}}
        <div class="mr-lista">
            {{-- Se ve con cualquier paquete por entregar (los que no tienen ubicación no están en la ruta, pero sí en la lista para
                 firmar) y con los recojos. La lista para firmar es solo de las entregas --}}
            <div class="me-dom-ruta" x-show="ruta.length || sinUbicacion.length">
                <span class="me-dom-sub" x-text="esHoy ? 'Ruta de hoy' : 'Ruta de ese día'"></span>
                <div class="me-dom-tramos">
                    <template x-for="t in tramos" :key="t.url">
                        <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-map" rel="noopener" x-bind:href="t.url" x-bind:target="'_blank'">
                            <span x-text="t.etiqueta"></span>
                        </x-filament::button>
                    </template>
                    {{-- PDF para imprimir con mis entregas del día que estoy mirando: quien recibe firma en la fila de su paquete.
                         El enlace lo arma la página (cambia con el día), así que "target" también va con x-bind: si no, se pierde --}}
                    <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-clipboard-document-check" rel="noopener" x-show="porEntregar.length" x-bind:href="urlLista" x-bind:target="'_blank'">
                        Lista para firmar
                    </x-filament::button>
                </div>
                {{-- La línea que une las paradas en el orden sugerido. Quien prefiere armar su propio recorrido la quita (queda guardado en el celular) --}}
                <label class="me-dom-check" x-show="ruta.length">
                    <x-filament::input.checkbox x-model="verRuta" />
                    <span>Ver ruta sugerida</span>
                </label>
            </div>

            <template x-for="p in ruta" :key="p.id">
                <article class="me-dom-item" :style="'--c:' + estado(p).color" x-on:click="abrirMapa(p.id)">
                    <div class="me-dom-cab">
                        <span class="me-dom-num" :class="{ recojo: p.tipo === 'recojo' }" x-text="p.parada"></span>
                        <span class="me-dom-nombre" x-text="p.nombre"></span>
                        <span class="me-dom-estado" x-text="estado(p).etiqueta"></span>
                    </div>
                    <div class="me-dom-dir" x-show="p.direccion" x-text="p.direccion"></div>
                    <div class="me-dom-casillero" x-show="casilleroDe(p)" x-text="casilleroDe(p)"></div>
                    <div class="me-dom-meta" x-text="detalle(p)"></div>
                    <div class="me-dom-pide-oficina" x-show="p.aviso_cliente" x-text="p.aviso_cliente"></div>
                    <div class="me-dom-recojo-nota" x-show="p.nota" x-text="p.nota"></div>
                </article>
            </template>

            <p class="me-dom-sub" x-show="sinUbicacion.length" x-text="'Sin ubicación en el mapa (' + sinUbicacion.length + ')'"></p>
            <template x-for="p in sinUbicacion" :key="p.id">
                <article class="me-dom-item" :style="'--c:' + estado(p).color">
                    <div class="me-dom-cab">
                        <span class="me-dom-nombre" x-text="p.nombre"></span>
                        <span class="me-dom-estado" :class="{ hueco: estado(p).hueco }" x-text="estado(p).etiqueta"></span>
                    </div>
                    <div class="me-dom-dir" x-show="p.direccion" x-text="p.direccion"></div>
                    <div class="me-dom-casillero" x-show="casilleroDe(p)" x-text="casilleroDe(p)"></div>
                    <div class="me-dom-meta" x-text="detalle(p)"></div>
                    <div class="me-dom-pide-oficina" x-show="p.aviso_cliente" x-text="p.aviso_cliente"></div>
                    <div class="me-dom-recojo-nota" x-show="p.nota" x-text="p.nota"></div>
                    <div class="me-dom-acciones">
                        <a x-show="esHoy && p.entregar" :href="p.entregar" x-text="p.entregar_texto || 'Entregar'">Entregar</a>
                        {{-- Un recojo sin ubicación no tiene parada en el mapa: su "Recogido" va aquí --}}
                        <button type="button" x-show="p.recoger && confirmarRecogido !== p.id" x-on:click="confirmarRecogido = p.id">Recogido</button>
                        <a x-show="p.llamar" :href="p.llamar">Llamar</a>
                        <a x-show="p.whatsapp" :href="p.whatsapp" target="_blank" rel="noopener">WhatsApp</a>
                        <button type="button" x-show="p.incidencia" x-on:click="$wire.mountAction('anotarIncidencia', { paquete: p.id })">Anotar incidencia</button>
                    </div>
                    <div class="me-dom-confirmar positivo" x-show="confirmarRecogido === p.id">
                        <p x-text="'¿Ya recogiste los paquetes de ' + p.nombre + '?'"></p>
                        <div class="me-dom-botones">
                            <x-filament::button color="success" x-on:click="marcarRecogido(p.id)">Sí, ya los recogí</x-filament::button>
                            <x-filament::button color="gray" x-on:click="confirmarRecogido = null">Cancelar</x-filament::button>
                        </div>
                    </div>
                </article>
            </template>

            <p class="me-dom-sub" x-show="sinPagar.length" x-text="'Aún sin pagar (' + sinPagar.length + ')'"></p>
            <template x-for="p in sinPagar" :key="p.id">
                <article class="me-dom-item" :style="'--c:' + estado(p).color" x-on:click="p.lat !== null && abrirMapa(p.id)">
                    <div class="me-dom-cab">
                        <span class="me-dom-nombre" x-text="p.nombre"></span>
                        <span class="me-dom-estado" :class="{ hueco: estado(p).hueco }" x-text="estado(p).etiqueta"></span>
                    </div>
                    <div class="me-dom-dir" x-show="p.direccion" x-text="p.direccion"></div>
                </article>
            </template>

            <p class="me-dom-sub" x-show="hechos.length" x-text="'Terminados (' + hechos.length + ')'"></p>
            <template x-for="p in hechos" :key="p.id">
                <article class="me-dom-item mr-hecho" :style="'--c:' + estado(p).color" x-on:click="p.lat !== null && abrirMapa(p.id)">
                    <div class="me-dom-cab">
                        <span class="me-dom-num chico" :class="{ recojo: p.tipo === 'recojo' }" x-text="glifo(p)"></span>
                        <span class="me-dom-nombre" x-text="p.nombre"></span>
                        <span class="me-dom-estado" x-text="estado(p).etiqueta + (p.entregado || p.recogido ? ' ' + (p.entregado || p.recogido) : '')"></span>
                    </div>
                    {{-- Sin ubicación no abre el mapa: "Anotar incidencia" va aquí --}}
                    <div class="me-dom-acciones" x-show="p.lat === null && p.incidencia">
                        <button type="button" x-on:click.stop="$wire.mountAction('anotarIncidencia', { paquete: p.id })">Anotar incidencia</button>
                    </div>
                </article>
            </template>

            <div class="me-dom-vacio" x-show="cargado && paquetes.length === 0" x-text="textoVacio"></div>
        </div>
    </div>
</x-filament-panels::page>