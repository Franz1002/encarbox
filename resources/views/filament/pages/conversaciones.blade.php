<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));

        // En la lista: la hora si es de hoy; si no, el día
        $cuando = fn ($momento): string => $momento->isToday()
            ? $momento->format('H:i')
            : ($momento->isYesterday() ? 'Ayer' : $momento->locale('es')->isoFormat('D MMM'));

        // Los separadores de día dentro de la conversación
        $dia = fn ($momento): string => $momento->isToday()
            ? 'Hoy'
            : ($momento->isYesterday() ? 'Ayer' : $momento->locale('es')->isoFormat('D [de] MMMM'));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/whatsapp-panel.css') }}">
    @endassets

    {{-- Cada 10 segundos: lo nuevo, y lo da por leído solo si alguien la está mirando (Conversaciones::refrescar) --}}
    <div class="wa {{ $telefono ? 'wa--abierta' : '' }}"
        wire:poll.10s="refrescar(!! (window.EncarboxSesion && window.EncarboxSesion.mirando && window.EncarboxSesion.mirando(120)))">
        {{-- Las personas --}}
        <aside class="wa-lista" aria-label="Conversaciones">
            <div class="wa-buscar">
                <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                    <x-filament::input type="search" wire:model.live.debounce.400ms="buscar"
                        placeholder="Nombre o celular" aria-label="Buscar una conversación" />
                </x-filament::input.wrapper>

                {{-- Todos · No leídos · Le escribieron, con cuántas hay en cada uno --}}
                <div class="wa-filtros" role="group" aria-label="Mostrar">
                    @foreach ($filtros as $clave => $nombre)
                        <button type="button" wire:click="filtrar('{{ $clave }}')"
                            class="wa-filtro {{ $filtro === $clave ? 'wa-filtro--elegido' : '' }}"
                            aria-pressed="{{ $filtro === $clave ? 'true' : 'false' }}">
                            {{ $nombre }}
                            @if (($cuentas[$clave] ?? 0) > 0)
                                <span class="wa-filtro__n {{ $clave === 'sin_leer' ? 'wa-filtro__n--nuevo' : '' }}">{{ $cuentas[$clave] }}</span>
                            @endif
                        </button>
                    @endforeach
                </div>
            </div>

            @if ($lista->isEmpty())
                <p class="wa-vacio">
                    @if ($buscar !== '')
                        No hay conversaciones con ese nombre o celular{{ $filtro !== 'todos' ? ' en «' . $filtros[$filtro] . '»' : '' }}.
                    @elseif ($filtro === 'sin_leer')
                        No hay mensajes sin leer.
                    @elseif ($filtro === 'escribieron')
                        Todavía ningún cliente escribió a este WhatsApp.
                    @else
                        Todavía no hay mensajes. Aparecen aquí cuando el sistema envía un aviso o un cliente escribe.
                    @endif
                </p>
            @else
                <ul class="wa-personas">
                    @foreach ($lista as $c)
                        <li wire:key="wa-c-{{ $c['telefono'] }}">
                            <button type="button" wire:click="abrir('{{ $c['telefono'] }}')"
                                class="wa-persona {{ $telefono === $c['telefono'] ? 'wa-persona--elegida' : '' }}"
                                @if ($telefono === $c['telefono']) aria-current="true" @endif>
                                <span class="wa-persona__arriba">
                                    <span class="wa-persona__nombre">@if ($c['fijado'] ?? false)<span class="wa-persona__pin" aria-hidden="true">📌</span> @endif{{ $c['nombre'] ?? $c['perfil'] ?? $c['numero'] }}</span>
                                    <span class="wa-persona__hora">{{ $cuando($c['cuando']) }}</span>
                                </span>
                                <span class="wa-persona__abajo">
                                    <span class="wa-persona__texto">{{ $c['mio'] ? 'Encarbox: ' : '' }}{{ $c['texto'] }}</span>
                                    @if ($c['sin_leer'] > 0 && $telefono !== $c['telefono'])
                                        <span class="wa-persona__nuevos" title="Mensajes sin leer">{{ $c['sin_leer'] }}</span>
                                    @endif
                                </span>
                                @if ($c['nombre'] || $c['perfil'])
                                    <span class="wa-persona__numero">{{ $c['numero'] }}@if ($c['nombre'] && $c['perfil']) · {{ $c['perfil'] }}@endif</span>
                                @endif
                            </button>
                        </li>
                    @endforeach

                    @if ($hayMas)
                        <li class="wa-mas">
                            <button type="button" wire:click="verMas" class="wa-mas__boton">
                                <span wire:loading.remove wire:target="verMas">Ver más conversaciones</span>
                                <span wire:loading wire:target="verMas">Cargando…</span>
                            </button>
                        </li>
                    @endif
                </ul>
            @endif
        </aside>

        {{-- Los mensajes --}}
        <section class="wa-hilo" aria-label="Mensajes" x-data="{ panel: false }">
            @if (! $contacto)
                <div class="wa-elige">
                    <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="wa-elige__icono" />
                    <p>Elige una conversación para leerla.</p>
                    <p class="wa-elige__nota">Aquí está todo lo que entra y sale por el número de avisos de Encarbox.</p>
                </div>
            @else
                <header class="wa-cabecera">
                    <button type="button" class="wa-volver" wire:click="cerrar" aria-label="Volver a la lista">
                        <x-filament::icon icon="heroicon-m-arrow-left" class="wa-volver__icono" />
                    </button>
                    <button type="button" class="wa-cabecera__quien" x-on:click="panel = true" title="Ver sus paquetes">
                        <strong>{{ $contacto['nombre'] ?? $contacto['perfil'] ?? $contacto['numero'] }}</strong>
                        <span>{{ $contacto['numero'] }}@if ($contacto['perfil'] && $contacto['nombre'] && $contacto['perfil'] !== $contacto['nombre']) · en su WhatsApp: {{ $contacto['perfil'] }}@endif @if ($contacto['de_baja']) · pidió no recibir mensajes @endif</span>
                    </button>
                    <button type="button" class="wa-cabecera__paquetes" x-on:click="panel = true" aria-label="Ver sus paquetes">
                        <x-filament::icon icon="heroicon-o-cube" class="wa-volver__icono" />
                        @if (count($paquetes) > 0)<span class="wa-cabecera__n">{{ count($paquetes) }}</span>@endif
                    </button>
                    <a class="wa-cabecera__llamar" href="tel:+{{ $contacto['telefono'] }}">Llamar</a>
                    <div class="wa-cabecera__mas" x-data="{ m: false }" x-on:click.outside="m = false" x-on:keydown.escape="m = false">
                        <button type="button" class="wa-cabecera__masbtn" x-on:click="m = ! m" x-bind:aria-expanded="m" aria-label="Opciones de la conversación">
                            <x-filament::icon icon="heroicon-m-ellipsis-vertical" class="wa-volver__icono" />
                        </button>
                        <div class="wa-cabecera__menu" x-show="m" x-cloak x-transition.opacity>
                            <button type="button" wire:click="fijar" x-on:click="m = false">{{ ($estado['fijado'] ?? false) ? 'Quitar de fijadas' : 'Fijar arriba' }}</button>
                            <button type="button" wire:click="marcarNoLeido" x-on:click="m = false">Marcar como no leída</button>
                        </div>
                    </div>
                </header>

                <div class="wa-mensajes" x-data
                    x-init="$nextTick(() => $el.scrollTop = $el.scrollHeight)"
                    x-on:wa-al-final.window="$nextTick(() => $el.scrollTop = $el.scrollHeight)">
                    @php $diaAnterior = null; @endphp
                    @foreach ($hilo as $m)
                        @if ($diaAnterior !== $m['cuando']->toDateString())
                            @php $diaAnterior = $m['cuando']->toDateString(); @endphp
                            <div class="wa-dia" wire:key="wa-d-{{ $diaAnterior }}"><span>{{ $dia($m['cuando']) }}</span></div>
                        @endif

                        <div wire:key="wa-m-{{ $m['id'] }}"
                            class="wa-globo {{ $m['mio'] ? 'wa-globo--mio' : 'wa-globo--suyo' }} {{ $m['fallo'] ? 'wa-globo--fallo' : '' }} {{ in_array($m['vista'], ['sticker', 'reaccion'], true) ? 'wa-globo--' . $m['vista'] : '' }} {{ $m['reaccion'] ? 'wa-globo--con-reaccion' : '' }}">
                            @if ($m['reenviado'])
                                <span class="wa-globo__reenviado">↪ Reenviado</span>
                            @endif
                            @if ($m['etiqueta'] || $m['paquete'])
                                <span class="wa-globo__etiqueta">
                                    {{ $m['etiqueta'] }}@if ($m['etiqueta'] && $m['paquete']) · @endif{{ $m['paquete'] ? 'Paquete ' . $m['paquete'] : '' }}
                                </span>
                            @endif

                            @if ($m['cita'])
                                <div class="wa-cita">
                                    <strong>{{ $m['cita']['de'] }}</strong>
                                    <span>{{ $m['cita']['texto'] }}</span>
                                </div>
                            @endif

                            @if ($a = $m['archivo'])
                                @if ($a['estado'] === 'listo' && $a['es'] === 'imagen' && $a['se_muestra'])
                                    <button type="button" class="wa-foto-enlace" title="Ver en grande"
                                        x-on:click="$dispatch('wa-lightbox', { src: @js($a['url']) })">
                                        <img src="{{ $a['url'] }}" loading="lazy" class="{{ $m['vista'] === 'sticker' ? 'wa-sticker' : 'wa-foto' }}"
                                            alt="{{ $m['vista'] === 'sticker' ? 'Sticker' : 'Foto' }}{{ $m['mio'] ? ' que mandó Encarbox' : ' que mandó el cliente' }}">
                                    </button>
                                @elseif ($a['estado'] === 'listo' && $a['es'] === 'audio')
                                    <div class="wa-audio">
                                        <span class="wa-audio__icono" aria-hidden="true">🎤</span>
                                        <audio controls preload="none" src="{{ $a['url'] }}" aria-label="{{ $a['nota_voz'] ? 'Nota de voz' : 'Audio' }}"></audio>
                                    </div>
                                @elseif ($a['estado'] === 'listo' && $a['es'] === 'video' && $a['se_muestra'])
                                    <video controls preload="metadata" src="{{ $a['url'] }}" class="wa-video" aria-label="Video"></video>
                                @elseif ($a['estado'] === 'listo')
                                    <div class="wa-doc">
                                        <span class="wa-doc__icono" aria-hidden="true">{{ $a['es'] === 'pdf' ? 'PDF' : '📄' }}</span>
                                        <span class="wa-doc__texto">
                                            <strong>{{ $a['nombre'] ?? 'Documento' }}</strong>
                                            @if ($a['peso'])<span>{{ $a['peso'] }}</span>@endif
                                        </span>
                                        <span class="wa-doc__botones">
                                            @if ($a['se_muestra'])
                                                <a href="{{ $a['url'] }}" target="_blank" rel="noopener">Abrir</a>
                                            @endif
                                            <a href="{{ $a['bajar'] }}">Descargar</a>
                                        </span>
                                    </div>
                                @else
                                    <p class="wa-archivo-nota wa-archivo-nota--{{ $a['estado'] }}">
                                        @switch ($a['estado'])
                                            @case ('bajando') ⏳ Bajando {{ $m['vista'] === 'audio' ? 'el audio' : ($m['vista'] === 'documento' ? 'el documento' : ($m['vista'] === 'video' ? 'el video' : 'la foto')) }}… aparece en un minuto. @break
                                            @case ('muy_grande') El archivo pesa más de 16 MB y no se bajó. Pídele que lo mande de otra forma. @break
                                            @case ('no_se_pudo') No se pudo bajar {{ $a['nombre'] ? '«' . $a['nombre'] . '»' : 'el archivo' }} de WhatsApp. @break
                                            @case ('borrado') {{ $a['nombre'] ? '«' . $a['nombre'] . '»' : 'El archivo' }} ya se borró: se guardan 90 días. @break
                                            @default {{ $a['del_sistema'] && $m['vista'] === 'imagen' ? '📷 El QR de cobro' : ($a['nombre'] ?? 'Archivo') }}
                                        @endswitch
                                    </p>
                                @endif
                            @endif

                            @if ($u = $m['ubicacion'])
                                <a class="wa-ubicacion" href="{{ $u['enlace'] }}" target="_blank" rel="noopener">
                                    <span class="wa-ubicacion__mapa" aria-hidden="true">
                                        <x-filament::icon icon="heroicon-s-map-pin" class="wa-ubicacion__pin" />
                                    </span>
                                    <span class="wa-ubicacion__texto">
                                        <strong>{{ $u['nombre'] ?? 'Ubicación' }}</strong>
                                        <span>{{ $u['direccion'] ?? $u['coordenadas'] }}</span>
                                        <span class="wa-ubicacion__abrir">Ver en Google Maps</span>
                                    </span>
                                </a>
                                @if ($u['para_domicilio'] && $m['paquete'])
                                    <p class="wa-globo__nota">La usó el sistema para el domicilio.</p>
                                @endif
                            @endif

                            @foreach ($m['contactos'] as $contactoCompartido)
                                <div class="wa-contacto">
                                    <span class="wa-contacto__icono" aria-hidden="true">👤</span>
                                    <span class="wa-contacto__texto">
                                        <strong>{{ $contactoCompartido['nombre'] }}</strong>
                                        @foreach ($contactoCompartido['telefonos'] as $telefonoCompartido)
                                            <a href="tel:{{ preg_replace('/[^\d+]/', '', $telefonoCompartido) }}">{{ $telefonoCompartido }}</a>
                                        @endforeach
                                    </span>
                                </div>
                            @endforeach

                            @if ($m['imagen_plantilla'] ?? null)
                                {{-- La imagen que el cliente vio arriba del aviso (el ticket con el QR): antes salía solo el texto --}}
                                <button type="button" class="wa-foto-enlace wa-plantilla" title="Ver en grande"
                                    x-on:click="$dispatch('wa-lightbox', { src: @js($m['imagen_plantilla']) })">
                                    <img src="{{ $m['imagen_plantilla'] }}" loading="lazy" class="wa-foto wa-plantilla__img"
                                        alt="La imagen del aviso que recibió el cliente, con su número de paquete y el QR.">
                                </button>
                            @endif

                            @if ($p = $m['pdf'])
                                @if ($p['url'])
                                    <a class="wa-doc wa-doc--enlace" href="{{ $p['url'] }}" target="_blank" rel="noopener">
                                        <span class="wa-doc__icono" aria-hidden="true">PDF</span>
                                        <span class="wa-doc__texto"><strong>{{ $p['nombre'] }}</strong><span>Abrir</span></span>
                                    </a>
                                @else
                                    <div class="wa-doc">
                                        <span class="wa-doc__icono" aria-hidden="true">PDF</span>
                                        <span class="wa-doc__texto"><strong>{{ $p['nombre'] }}</strong></span>
                                    </div>
                                @endif
                            @endif

                            @if (filled($m['texto']))
                                {{-- Los enlaces se tocan, como en WhatsApp (4 de diciembre): el texto va escapado antes --}}
                                <p class="wa-globo__texto">@if ($m['vista'] === 'boton')Tocó «{{ $m['texto'] }}»@else{!! \App\Support\TextoConEnlaces::html($m['texto']) !!}@endif</p>
                            @endif

                            @if ($b = $m['boton_enlace'])
                                <div class="wa-botones">
                                    <a class="wa-botones__boton wa-botones__boton--enlace" href="{{ $b['url'] }}" target="_blank" rel="noopener noreferrer">
                                        <x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="wa-botones__icono" />
                                        {{ $b['texto'] }}
                                    </a>
                                </div>
                            @endif

                            @if ($m['botones'] !== [])
                                <div class="wa-botones">
                                    @foreach ($m['botones'] as $boton)
                                        <span class="wa-botones__boton">{{ $boton }}</span>
                                    @endforeach
                                </div>
                            @endif

                            @if ($m['fallo'])
                                <p class="wa-globo__fallo">No llegó. {{ $m['fallo'] }}</p>
                            @endif

                            <span class="wa-globo__pie">
                                @if ($m['mio']){{ $m['autor'] }} · @endif{{ $m['cuando']->format('H:i') }}
                                @if ($m['palomitas'] && ! $m['fallo'])
                                    <span class="wa-palomitas wa-palomitas--{{ $m['palomitas'] }}"
                                        title="{{ ['enviado' => 'Enviado', 'entregado' => 'Entregado', 'leido' => 'Leído'][$m['palomitas']] }}">
                                        <svg viewBox="0 0 18 11" aria-hidden="true">
                                            @if ($m['palomitas'] === 'enviado')
                                                <path d="M1.5 6 5 9.5 12 1.5" />
                                            @else
                                                <path d="M1 6 4.5 9.5 11.5 1.5" /><path d="M7.5 8.6 8.5 9.5 15.5 1.5" />
                                            @endif
                                        </svg>
                                        <span class="sr-only">{{ ['enviado' => 'Enviado', 'entregado' => 'Entregado', 'leido' => 'Leído'][$m['palomitas']] }}</span>
                                    </span>
                                @endif
                            </span>

                            @if ($m['reaccion'])
                                <span class="wa-reaccion" title="El cliente reaccionó">{{ $m['reaccion'] }}</span>
                            @endif

                            @if ($activo && $abiertaHasta && $m['wamid'])
                                {{-- Reaccionar (a lo del cliente) y responder citando (B, 23 de diciembre) --}}
                                <div class="wa-acc" x-data="{ abierto: false }" x-on:click.outside="abierto = false" x-on:keydown.escape="abierto = false">
                                    <button type="button" class="wa-acc__btn" x-on:click.stop="abierto = ! abierto" x-bind:aria-expanded="abierto" aria-label="Opciones del mensaje">
                                        <x-filament::icon icon="heroicon-m-chevron-down" class="wa-acc__icono" />
                                    </button>
                                    <div class="wa-acc__menu" x-show="abierto" x-cloak x-transition.opacity>
                                        @unless ($m['mio'])
                                            <div class="wa-acc__emojis">
                                                @foreach ($emojisReaccion as $emoji)
                                                    <button type="button" class="wa-acc__emoji" wire:click="reaccionar(@js($m['wamid']), @js($emoji))" x-on:click="abierto = false" aria-label="Reaccionar con {{ $emoji }}">{{ $emoji }}</button>
                                                @endforeach
                                            </div>
                                        @endunless
                                        <button type="button" class="wa-acc__responder" wire:click="citar(@js($m['wamid']))" x-on:click="abierto = false">
                                            <x-filament::icon icon="heroicon-m-arrow-uturn-left" class="wa-acc__responder-icono" />
                                            Responder
                                        </button>
                                    </div>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>

                <footer class="wa-responder">
                    @if (! $activo)
                        <p class="wa-responder__nota">El envío por WhatsApp está apagado en este sistema: solo se puede leer.</p>
                    @elseif ($abiertaHasta)
                        @if ($citandoPreview)
                            <div class="wa-citando">
                                <span class="wa-citando__texto">
                                    <strong>{{ $citandoPreview['de'] }}</strong>
                                    <span>{{ $citandoPreview['texto'] }}</span>
                                </span>
                                <button type="button" class="wa-citando__quitar" wire:click="cancelarCita" aria-label="Cancelar la respuesta">
                                    <x-filament::icon icon="heroicon-m-x-mark" class="wa-herramienta__icono" />
                                </button>
                            </div>
                        @endif
                        @if ($adjuntoDatos)
                            <div class="wa-adjunto">
                                @if ($adjuntoDatos['vista'])
                                    <img src="{{ $adjuntoDatos['vista'] }}" alt="" class="wa-adjunto__vista">
                                @else
                                    <span class="wa-doc__icono" aria-hidden="true">📄</span>
                                @endif
                                <span class="wa-adjunto__texto">
                                    <strong>{{ $adjuntoDatos['nombre'] }}</strong>
                                    <span>{{ $adjuntoDatos['foto'] ? 'Foto' : 'Documento' }}@if ($adjuntoDatos['peso']) · {{ $adjuntoDatos['peso'] }}@endif · lo que escribas va debajo</span>
                                </span>
                                <button type="button" class="wa-adjunto__quitar" wire:click="quitarAdjunto" aria-label="Quitar el archivo">
                                    <x-filament::icon icon="heroicon-m-x-mark" class="wa-herramienta__icono" />
                                </button>
                            </div>
                        @endif
                        <p class="wa-subiendo" wire:loading wire:target="adjunto">Subiendo el archivo…</p>

                        <form wire:submit="enviar" class="wa-responder__form">
                            <div class="wa-herramientas">
                                <label class="wa-herramienta" title="Mandar una foto o un documento">
                                    <x-filament::icon icon="heroicon-m-paper-clip" class="wa-herramienta__icono" />
                                    <span class="sr-only">Mandar una foto o un documento</span>
                                    <input type="file" wire:model="adjunto" class="sr-only"
                                        accept="image/jpeg,image/png,image/webp,.pdf,.doc,.docx,.xls,.xlsx,.txt">
                                </label>
                                <label class="wa-herramienta wa-herramienta--camara" title="Tomar una foto">
                                    <x-filament::icon icon="heroicon-m-camera" class="wa-herramienta__icono" />
                                    <span class="sr-only">Tomar una foto</span>
                                    <input type="file" wire:model="adjunto" class="sr-only" accept="image/*" capture="environment">
                                </label>
                            </div>
                            <textarea wire:model="texto" rows="1" maxlength="{{ $largoMaximo }}" class="wa-responder__campo"
                                placeholder="{{ $adjuntoDatos ? 'Escribe algo debajo (si quieres)' : 'Escribe una respuesta' }}" aria-label="Respuesta"
                                x-data x-on:keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); $wire.enviar() }"
                                x-on:wa-enfocar.window="$nextTick(() => $el.focus())"></textarea>
                            <x-filament::button type="submit" icon="heroicon-m-paper-airplane" wire:loading.attr="disabled" wire:target="enviar,adjunto">
                                Enviar
                            </x-filament::button>
                        </form>
                        <p class="wa-responder__nota">
                            Puedes responder gratis hasta
                            {{ $abiertaHasta->isToday() ? 'hoy' : 'mañana' }} a las {{ $abiertaHasta->format('H:i') }}.
                            El cliente lo recibe desde el número de avisos.
                        </p>
                    @else
                        <p class="wa-responder__nota wa-responder__nota--cerrada">
                            No se le puede escribir ahora: WhatsApp solo deja responder durante las 24 horas siguientes al último mensaje del cliente.
                            Cuando vuelva a escribir, se abre de nuevo.
                        </p>
                    @endif
                </footer>

                {{-- Los paquetes del cliente, al lado (C, 23 de diciembre): el estado, el casillero, lo que debe y los
                     botones para entregar o ver. Se abre tocando su nombre --}}
                <div class="wa-panel-fondo" x-show="panel" x-cloak x-transition.opacity x-on:click="panel = false"></div>
                <aside class="wa-panel" x-show="panel" x-cloak x-transition
                    x-on:keydown.escape.window="panel = false" aria-label="Paquetes del cliente">
                    <header class="wa-panel__cab">
                        <div class="wa-panel__quien">
                            <strong>{{ $contacto['nombre'] ?? $contacto['perfil'] ?? $contacto['numero'] }}</strong>
                            <span>{{ $contacto['numero'] }}</span>
                        </div>
                        <button type="button" class="wa-panel__cerrar" x-on:click="panel = false" aria-label="Cerrar">
                            <x-filament::icon icon="heroicon-m-x-mark" class="wa-volver__icono" />
                        </button>
                    </header>

                    <div class="wa-panel__cuerpo">
                        {{-- Una nota interna que el cliente no ve (D, 23 de diciembre) --}}
                        <div class="wa-nota">
                            <label class="wa-nota__titulo" for="wa-nota">Nota interna <span>· el cliente no la ve</span></label>
                            <textarea id="wa-nota" class="wa-nota__campo" wire:model="nota" rows="2" maxlength="1000" placeholder="Ej.: llamar mañana, debe Bs 6…"></textarea>
                            <button type="button" class="wa-nota__guardar" wire:click="guardarNota" wire:loading.attr="disabled" wire:target="guardarNota">Guardar nota</button>
                        </div>

                        <p class="wa-panel__titulo">{{ count($paquetes) === 1 ? '1 paquete' : count($paquetes) . ' paquetes' }}</p>
                        @forelse ($paquetes as $pq)
                            <article class="wa-pq">
                                <div class="wa-pq__arriba">
                                    <span class="wa-pq__codigo">{{ $pq['codigo'] }}</span>
                                    <span class="wa-pq__estado wa-pq__estado--{{ $pq['color'] }}">{{ $pq['estado'] }}</span>
                                </div>
                                <p class="wa-pq__desc">{{ $pq['descripcion'] }}</p>
                                <div class="wa-pq__datos">
                                    @if ($pq['casillero'])<span>Casillero <strong>{{ $pq['casillero'] }}</strong></span>@endif
                                    @if ($pq['domicilio'])<span>A domicilio</span>@endif
                                    @if ($pq['a_cobrar'] !== null)<span>A cobrar <strong>{{ $pq['a_cobrar'] > 0 ? $pq['bs'] : 'nada' }}</strong></span>@endif
                                </div>
                                <div class="wa-pq__botones">
                                    @if ($pq['entregar'])<a class="wa-pq__boton wa-pq__boton--primario" href="{{ $pq['entregar'] }}">Entregar</a>@endif
                                    @if ($pq['enviar_domicilio'] ?? null)<a class="wa-pq__boton" href="{{ $pq['enviar_domicilio'] }}">A domicilio</a>@endif
                                    <a class="wa-pq__boton" href="{{ $pq['detalle'] }}">Ver</a>
                                </div>
                            </article>
                        @empty
                            <p class="wa-panel__vacio">Este celular no tiene paquetes registrados.</p>
                        @endforelse
                    </div>
                </aside>
            @endif
        </section>
    </div>

    {{-- Ver una foto o la imagen del aviso en grande, sin salir del chat (A, 23 de diciembre) --}}
    <div class="wa-lightbox" x-data="{ abierta: false, src: '' }" x-cloak
        x-show="abierta" x-transition.opacity
        x-on:wa-lightbox.window="src = $event.detail.src; abierta = true"
        x-on:keydown.escape.window="abierta = false"
        x-on:click="abierta = false" role="dialog" aria-modal="true" aria-label="Imagen en grande">
        <img class="wa-lightbox__img" x-bind:src="src" x-on:click.stop alt="Imagen en grande">
        <a class="wa-lightbox__abrir" x-bind:href="src" target="_blank" rel="noopener" x-on:click.stop>Abrir en una pestaña</a>
        <button type="button" class="wa-lightbox__cerrar" x-on:click="abierta = false" aria-label="Cerrar">
            <x-filament::icon icon="heroicon-m-x-mark" class="wa-volver__icono" />
        </button>
    </div>
</x-filament-panels::page>
