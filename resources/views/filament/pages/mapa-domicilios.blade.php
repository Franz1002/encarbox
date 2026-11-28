<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('vendor/leaflet/leaflet.css') }}">
        <link rel="stylesheet" href="{{ $v('css/mapa-encarbox.css') }}">
        <link rel="stylesheet" href="{{ $v('css/mapa-domicilios.css') }}">
        <script src="{{ $v('vendor/leaflet/leaflet.js') }}"></script>
        {{-- El giro del mapa (se apaga en "Uso de mapas"). Tiene que cargar después de Leaflet y antes del mapa --}}
        @if (\App\Services\UsoMapas::giroActivo())
            <script src="{{ $v('vendor/leaflet-rotate/leaflet-rotate-src.js') }}"></script>
        @endif
        <script src="{{ $v('js/mapa-encarbox.js') }}"></script>
        <script src="{{ $v('js/mapa-domicilios.js') }}"></script>
    @endassets

    <div class="me-dom" wire:ignore x-data="mapaDomicilios(@js($config))" x-on:domicilios-cambio.window="cargar()">
        {{-- Filtros --}}
        <div class="me-dom-filtros">
            <div class="me-dom-dia">
                <x-filament::input.wrapper class="me-dom-fecha">
                    <x-filament::input type="date" x-model="fecha" aria-label="Día de entrega" />
                </x-filament::input.wrapper>
                <x-filament::button color="gray" x-on:click="fecha = hoy">Hoy</x-filament::button>
                <x-filament::button color="gray" x-on:click="fecha = siguiente">
                    <span x-text="etiquetaSiguiente"></span>
                </x-filament::button>
            </div>

            <x-filament::input.wrapper class="me-dom-repartidor">
                <x-filament::input.select x-model="repartidor" aria-label="Repartidor">
                    <option value="">Todos los repartidores</option>
                    <option value="{{ auth()->id() }}">Mis entregas</option>
                    <option value="sin">Sin repartidor</option>
                    @foreach ($repartidores as $id => $nombre)
                        <option value="{{ $id }}">{{ $nombre }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>

            <div class="me-dom-checks">
                <label class="me-dom-check">
                    <x-filament::input.checkbox x-model="verEntregados" />
                    <span>Ver entregados</span>
                </label>
                <label class="me-dom-check">
                    <x-filament::input.checkbox x-model="verZonas" />
                    <span>Ver zonas de precio</span>
                </label>
                <label class="me-dom-check">
                    <x-filament::input.checkbox x-model="verRuta" />
                    <span>Ver ruta sugerida</span>
                </label>
            </div>
        </div>

        {{-- Resumen del día --}}
        <div class="me-dom-resumen">
            <span class="me-dom-titulo" x-text="titulo"></span>
            <template x-for="e in resumen" :key="e.clave">
                <span class="me-dom-estado" :class="{ hueco: e.hueco }" :style="'--c:' + e.color" x-text="e.etiqueta + ': ' + e.total"></span>
            </template>
            <span class="me-dom-hora" x-show="cargado" x-text="error ? 'Sin conexión, reintentando…' : 'Actualizado ' + actualizado"></span>
        </div>

        {{-- Cobros que piden atención: llevan 23 horas o más sin pago, o ya vencieron. Va arriba del mapa para verlo sin buscar --}}
        <div class="me-dom-alerta" x-show="cobrosEnAlerta.length" x-cloak>
            <span class="me-dom-sub">Cobros sin pagar</span>
            <span x-text="textoAlertaCobros"></span>
            <div class="me-dom-alerta-lista">
                <template x-for="p in cobrosEnAlerta" :key="'alerta' + p.id">
                    <button type="button" x-on:click="seleccionar(p.id)">
                        <span class="me-dom-codigo" x-text="p.codigo"></span>
                        <span x-text="p.nombre"></span>
                        <span class="me-dom-alerta-hora" x-text="p.cobro_alerta_texto"></span>
                    </button>
                </template>
            </div>
        </div>

        <div class="me-dom-grid">
            {{-- Mapa y ficha del paquete elegido --}}
            <div class="me-dom-mapa">
                <div x-ref="mapa" class="mapa-encarbox" :class="{ ubicando: ubicando !== null }"></div>

                <div class="me-dom-aviso" x-show="ubicando !== null" x-cloak>
                    <span x-text="textoUbicando"></span>
                    <button type="button" x-on:click="ubicando = null">Cancelar</button>
                </div>

                <template x-if="actual && ubicando === null">
                    <div class="me-dom-ficha" x-ref="ficha" :style="'--c:' + estado(actual).color">
                        <button type="button" class="me-dom-cerrar" x-on:click="cerrar()" aria-label="Cerrar">×</button>

                        <div class="me-dom-cab">
                            <span class="me-dom-num" :class="{ recojo: actual.tipo === 'recojo' }" x-show="actual.parada" x-text="actual.parada"></span>
                            <span class="me-dom-codigo" x-text="actual.codigo"></span>
                            <span class="me-dom-estado" :class="{ hueco: estado(actual).hueco }" x-text="estado(actual).etiqueta"></span>
                        </div>
                        <div class="me-dom-nombre" x-text="actual.nombre"></div>
                        <div class="me-dom-dir" x-show="actual.direccion" x-text="actual.direccion"></div>
                        <div class="me-dom-casillero" x-show="casilleroDe(actual)" x-text="casilleroDe(actual)"></div>
                        <div class="me-dom-meta" x-text="detalle(actual, true)"></div>
                        {{-- El cliente pidió recogerlo en la oficina con el paquete en camino o el pago por confirmar (DevolucionDomicilio::aviso) --}}
                        <p class="me-dom-pide-oficina" x-show="actual.aviso_cliente" x-text="actual.aviso_cliente"></p>
                        {{-- Un recojo: la nota de quien lo programó en Vendedores --}}
                        <p class="me-dom-recojo-nota" x-show="actual.nota" x-text="actual.nota"></p>

                        <label class="me-dom-asignar" x-show="actual.asignar">
                            <span>Repartidor</span>
                            <x-filament::input.wrapper>
                                <x-filament::input.select x-on:change="asignar(actual.id, $event.target.value)">
                                    <template x-for="r in opcionesRepartidor(actual)" :key="'r' + r.id">
                                        <option :value="r.id" x-text="r.nombre" :selected="r.id === (actual.repartidor_id || 0)"></option>
                                    </template>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </label>

                        {{-- Cobro por adelantado: cobrar, confirmar el pago --}}
                        <p class="me-dom-cobro" :class="{ alerta: actual.cobro_alerta }" x-show="actual.cobro" x-text="actual.cobro"></p>
                        <p class="me-dom-envio" :class="{ alerta: actual.envio_alerta }" x-show="actual.envio" x-text="actual.envio"></p>
                        {{-- Por qué el sistema no le puede enviar este cobro (el cliente no escribió en 24 horas, pidió la baja,
                             falta el QR): se dice aquí, y "Enviar cobro" no se ofrece. Antes se sabía recién al tocarlo --}}
                        <p class="me-dom-envio" x-show="actual.cobro_auto_falta" x-text="actual.cobro_auto_falta"></p>
                        <p class="me-dom-comprobante" x-show="actual.comprobante" x-text="actual.comprobante"></p>
                        {{-- Entregado: dónde se dejó y a qué distancia de la ubicación del cliente (en el mapa, el rombo) --}}
                        <p class="me-dom-lugar" :class="{ alerta: actual.lugar && actual.lugar.lejos }" x-show="actual.lugar" x-text="actual.lugar ? actual.lugar.frase : ''"></p>

                        <div class="me-dom-botones" x-show="actual.cobrar || actual.confirmar">
                            <x-filament::button color="success" icon="heroicon-m-banknotes" x-show="actual.confirmar" x-on:click="$wire.mountAction('confirmarPago', { paquete: actual.id })">
                                Confirmar pago
                            </x-filament::button>
                            <x-filament::button icon="heroicon-m-qr-code" x-show="actual.cobrar && ! actual.confirmar" x-on:click="$wire.mountAction('cobrar', { paquete: actual.id })">
                                <span x-text="textoCobrar(actual)"></span>
                            </x-filament::button>
                            <x-filament::button color="gray" x-show="actual.cobrar && actual.confirmar" x-on:click="$wire.mountAction('cobrar', { paquete: actual.id })">
                                <span x-text="textoCobrar(actual)"></span>
                            </x-filament::button>
                        </div>

                        <div class="me-dom-botones" x-show="! confirmarNoEstaba && (actual.entregar || actual.no_estaba)">
                            <x-filament::button tag="a" color="success" icon="heroicon-m-check-circle" x-show="actual.entregar" x-bind:href="actual.entregar">
                                <span x-text="actual.entregar_texto || 'Entregar'">Entregar</span>
                            </x-filament::button>
                            <x-filament::button color="danger" outlined icon="heroicon-m-x-circle" x-show="actual.no_estaba" x-on:click="confirmarNoEstaba = true">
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

                        {{-- Un recojo de un vendedor (App\Services\Recojos): "Recogido", con un "Sí" antes, porque no se deshace.
                             Lo ve quien va y el administrador --}}
                        <div class="me-dom-botones" x-show="actual.recoger && ! confirmarRecogido">
                            <x-filament::button color="success" icon="heroicon-m-check-circle" x-on:click="confirmarRecogido = true">
                                Recogido
                            </x-filament::button>
                        </div>

                        <div class="me-dom-confirmar positivo" x-show="confirmarRecogido">
                            <p x-text="'¿Ya se recogieron los paquetes de ' + actual.nombre + '?'"></p>
                            <div class="me-dom-botones">
                                <x-filament::button color="success" x-on:click="marcarRecogido(actual.id)">Sí, recogidos</x-filament::button>
                                <x-filament::button color="gray" x-on:click="confirmarRecogido = false">Cancelar</x-filament::button>
                            </div>
                        </div>

                        <div class="me-dom-acciones">
                            {{-- El sistema envía el cobro por WhatsApp; "a mano" abre WhatsApp con el texto listo --}}
                            <button type="button" x-show="actual.cobro_auto" x-bind:disabled="enviando" x-on:click="enviarCobro(actual.id)" x-text="actual.cobro_enviado ? 'Reenviar cobro' : 'Enviar cobro'"></button>
                            <a x-show="actual.cobro_whatsapp" :href="actual.cobro_whatsapp" target="_blank" rel="noopener" x-on:click="cobroAMano(actual.id)" x-text="actual.cobro_auto ? 'Enviar a mano' : (actual.cobro_auto_falta ? 'Enviar cobro a mano' : 'Enviar cobro por WhatsApp')"></a>
                            <a x-show="actual.qr" :href="actual.qr" target="_blank" rel="noopener">Ver QR</a>
                            <a x-show="actual.comprobante_url" :href="actual.comprobante_url" target="_blank" rel="noopener">Ver comprobante</a>
                            <a x-show="actual.llamar" :href="actual.llamar">Llamar</a>
                            <a x-show="actual.whatsapp && ! actual.cobro_whatsapp" :href="actual.whatsapp" target="_blank" rel="noopener">WhatsApp</a>
                            <a x-show="actual.llegar" :href="actual.llegar" target="_blank" rel="noopener">Cómo llegar</a>
                            <a x-show="actual.lugar" :href="actual.lugar ? actual.lugar.mapa : null" target="_blank" rel="noopener">Ver dónde se entregó</a>
                            <a x-show="actual.ver" :href="actual.ver">Ver paquete</a>
                            {{-- Un problema con el paquete (dañado, perdido…): queda en Incidencias (App\Services\Incidencias) --}}
                            <button type="button" x-show="actual.incidencia" x-on:click="$wire.mountAction('anotarIncidencia', { paquete: actual.id })">Anotar incidencia</button>
                            <button type="button" x-on:click="empezarUbicar(actual.id)" x-text="actual.lat === null ? 'Ubicar en el mapa' : 'Corregir ubicación'"></button>
                            <button type="button" x-show="actual.quitar" x-on:click="$wire.mountAction('quitarDomicilio', { paquete: actual.id })">Quitar domicilio</button>
                        </div>
                    </div>
                </template>
            </div>

            {{-- Lista: primero la ruta en orden, luego lo demás --}}
            <div class="me-dom-lista" x-ref="lista">
                {{-- Quién está en ruta ahora y dónde (solo lo ve el administrador, mirando hoy). Tocar a uno lleva el mapa hasta él --}}
                <div class="me-dom-vivo" x-show="repartidoresVivo.length" x-cloak>
                    <span class="me-dom-sub">En ruta ahora</span>
                    <template x-for="r in repartidoresVivo" :key="'vivo' + r.id">
                        <button type="button" class="me-dom-vivo-fila" :class="{ viejo: sinSenal(r) || r.lat === null }" x-bind:disabled="r.lat === null" x-on:click="verRepartidor(r)">
                            <span class="me-dom-vivo-punto" :style="'--c:' + colorRuta()" x-text="r.iniciales"></span>
                            <span class="me-dom-vivo-texto">
                                <span class="me-dom-vivo-nombre" x-text="r.nombre"></span>
                                <span class="me-dom-vivo-dato" x-text="textoVivo(r)"></span>
                            </span>
                        </button>
                    </template>
                </div>

                {{-- Asignar de una vez los que todavía no tienen repartidor --}}
                <div class="me-dom-masivo" x-show="sinAsignar.length" x-cloak>
                    <span class="me-dom-sub">Asignar repartidor</span>
                    <span x-text="sinAsignar.length === 1 ? 'Hay 1 paquete por entregar sin repartidor.' : 'Hay ' + sinAsignar.length + ' paquetes por entregar sin repartidor.'"></span>
                    <div class="me-dom-masivo-fila">
                        <x-filament::input.wrapper>
                            <x-filament::input.select x-model="repartidorMasivo" aria-label="Repartidor para los paquetes sin asignar">
                                <option value="">Elegir repartidor</option>
                                @foreach ($config['repartidores'] as $r)
                                    <option value="{{ $r['id'] }}">{{ $r['nombre'] }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                        <x-filament::button x-on:click="asignarTodos()" x-bind:class="{ 'me-dom-apagado': repartidorMasivo === '' || asignando }" x-bind:aria-disabled="repartidorMasivo === '' || asignando">
                            <span x-text="sinAsignar.length === 1 ? 'Asignar' : 'Asignar los ' + sinAsignar.length"></span>
                        </x-filament::button>
                    </div>
                </div>

                {{-- Se ve con cualquier paquete por entregar (los que no tienen ubicación no están en la ruta, pero sí en la lista
                     para firmar) y con los recojos de la ruta. La lista para firmar es solo de las entregas --}}
                <div class="me-dom-ruta" x-show="porEntregar.length || ruta.length">
                    <span class="me-dom-sub" x-show="ruta.length">Ruta sugerida</span>
                    <span x-show="resumenRuta" x-text="resumenRuta"></span>
                    <span class="me-dom-nota" x-show="rutaMezclada">Esta ruta junta los paquetes de todos. Para ver la de un repartidor, elígelo en el filtro de arriba. La lista para firmar sale separada: una por repartidor.</span>
                    <div class="me-dom-tramos">
                        {{-- "Abrir la ruta en Google Maps" sale del sistema: abre en otra pestaña. Como el enlace lo pone Alpine, el target
                             también (mira la nota de "Lista para firmar", más abajo) --}}
                        <template x-for="t in tramos" :key="t.url">
                            <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-map" rel="noopener" x-bind:href="t.url" x-bind:target="'_blank'">
                                <span x-text="t.etiqueta"></span>
                            </x-filament::button>
                        </template>
                        {{-- PDF para imprimir, con el día y el repartidor del filtro: quien recibe firma en la fila de su paquete.
                             El botón solo escribe target="_blank" si recibe el enlace desde PHP; como aquí lo arma Alpine, también pone el target --}}
                        <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-clipboard-document-check" rel="noopener" x-show="porEntregar.length" x-bind:href="urlLista" x-bind:target="'_blank'">
                            Lista para firmar
                        </x-filament::button>
                        {{-- La misma lista en Excel, una hoja por repartidor: se descarga, no abre otra pestaña --}}
                        <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-table-cells" x-show="porEntregar.length && urlListaExcel" x-bind:href="urlListaExcel">
                            Excel
                        </x-filament::button>
                    </div>
                </div>

                <template x-for="p in ruta" :key="p.id">
                    <article class="me-dom-item" :class="{ sel: p.id === seleccionado }" :style="'--c:' + estado(p).color" :data-id="p.id" x-on:click="seleccionar(p.id)">
                        <div class="me-dom-cab">
                            <span class="me-dom-num" :class="{ hueco: estado(p).hueco, recojo: p.tipo === 'recojo' }" x-text="p.parada"></span>
                            <span class="me-dom-codigo" x-text="p.codigo"></span>
                            <span class="me-dom-estado" :class="{ hueco: estado(p).hueco }" x-text="estado(p).etiqueta"></span>
                        </div>
                        <div class="me-dom-nombre" x-text="p.nombre"></div>
                        <div class="me-dom-dir" x-show="p.direccion" x-text="p.direccion"></div>
                        <div class="me-dom-casillero" x-show="casilleroDe(p)" x-text="casilleroDe(p)"></div>
                        <div class="me-dom-meta" x-text="detalle(p)"></div>
                        <div class="me-dom-pide-oficina" x-show="p.aviso_cliente" x-text="p.aviso_cliente"></div>
                        <div class="me-dom-recojo-nota" x-show="p.nota" x-text="p.nota"></div>
                    </article>
                </template>

                <p class="me-dom-sub" x-show="otros.length" x-text="'Fuera de la ruta (' + otros.length + ')'"></p>

                <template x-for="p in otros" :key="p.id">
                    <article class="me-dom-item" :class="{ sel: p.id === seleccionado }" :style="'--c:' + estado(p).color" :data-id="p.id" x-on:click="seleccionar(p.id)">
                        <div class="me-dom-cab">
                            <span class="me-dom-num chico" :class="{ hueco: estado(p).hueco, recojo: p.tipo === 'recojo' }" x-text="glifo(p)"></span>
                            <span class="me-dom-codigo" x-text="p.codigo"></span>
                            <span class="me-dom-estado" :class="{ hueco: estado(p).hueco }" x-text="estado(p).etiqueta"></span>
                        </div>
                        <div class="me-dom-nombre" x-text="p.nombre"></div>
                        <div class="me-dom-dir" x-show="p.direccion" x-text="p.direccion"></div>
                        <div class="me-dom-casillero" x-show="casilleroDe(p)" x-text="casilleroDe(p)"></div>
                        <div class="me-dom-meta" x-text="detalle(p)"></div>
                        <div class="me-dom-pide-oficina" x-show="p.aviso_cliente" x-text="p.aviso_cliente"></div>
                        <div class="me-dom-recojo-nota" x-show="p.nota" x-text="p.nota"></div>
                    </article>
                </template>

                <p class="me-dom-sub" x-show="sinUbicacion.length" x-text="'Sin ubicación (' + sinUbicacion.length + ')'"></p>

                <template x-for="p in sinUbicacion" :key="p.id">
                    <article class="me-dom-item" :class="{ sel: p.id === seleccionado }" :style="'--c:' + estado(p).color" :data-id="p.id" x-on:click="seleccionar(p.id)">
                        <div class="me-dom-cab">
                            <span class="me-dom-codigo" x-text="p.codigo"></span>
                            <span class="me-dom-estado" :class="{ hueco: estado(p).hueco }" x-text="estado(p).etiqueta"></span>
                        </div>
                        <div class="me-dom-nombre" x-text="p.nombre"></div>
                        <div class="me-dom-dir" x-show="p.direccion" x-text="p.direccion"></div>
                        <div class="me-dom-casillero" x-show="casilleroDe(p)" x-text="casilleroDe(p)"></div>
                        <div class="me-dom-meta" x-text="detalle(p)"></div>
                        <div class="me-dom-pide-oficina" x-show="p.aviso_cliente" x-text="p.aviso_cliente"></div>
                        <div class="me-dom-recojo-nota" x-show="p.nota" x-text="p.nota"></div>
                        <div class="me-dom-acciones">
                            <button type="button" x-on:click.stop="empezarUbicar(p.id)">Ubicar en el mapa</button>
                        </div>
                    </article>
                </template>

                <div class="me-dom-vacio" x-show="cargado && visibles.length === 0">No hay domicilios ni recojos para este día.</div>
            </div>
        </div>
    </div>
</x-filament-panels::page>
