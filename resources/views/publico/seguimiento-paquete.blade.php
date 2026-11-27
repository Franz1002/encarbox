{{--
    Seguimiento del paquete: lo que ve quien acertó el número y los 4 dígitos (SeguimientoController). Los textos
    los arma App\Services\SeguimientoPaquete::estado(); aquí solo se acomodan. Sin montos, sin el nombre del
    cliente y sin la dirección escrita. Mientras va en camino, el mapa (el propio, no Mapbox: así las visitas de
    la web no gastan cargas) y la página se actualizan solas (public/js/seguimiento.js).
    Estilos en public/css/seguimiento.css.
--}}
@extends('publico.layout')

@section('titulo', 'Paquete ' . $paquete->codigo . ' | Encarbox')
@section('descripcion', 'Seguimiento de un paquete de Encarbox.')

@php
    $s = config('encarbox.sitio');
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    $e = $estado;
    $repartidor = $e['repartidor'];
    $palabras = ['hecho' => 'listo', 'ahora' => 'ahora', 'aviso' => 'atención', 'falta' => 'pendiente'];
    $consulta = rawurlencode('Hola, consulto por mi paquete ' . $paquete->codigo . '.');
    $llevar = rawurlencode('Hola, prefiero que me lleven a domicilio mi paquete ' . $paquete->codigo . '.');

    // Lo que necesita la página para actualizarse sola y dibujar el mapa
    $datos = [
        'url' => route('seguimiento.en-vivo', ['codigo' => $paquete->codigo]),
        'version' => $vivo['version'],
        'actualizar' => $vivo['actualizar'],
        'mapa' => $e['mapa'],
        'destino' => $vivo['destino'],
        'repartidor' => $vivo['repartidor'],
        'sin_senal' => $vivo['sin_senal'],
        'nombre' => $repartidor['nombre'] ?? null,
        'oficina' => config('encarbox.oficina'),
    ];
@endphp

@push('cabeza')
    <meta name="robots" content="noindex, nofollow">
    @if ($e['mapa'])
        <link rel="stylesheet" href="{{ $v('vendor/leaflet/leaflet.css') }}">
        <link rel="stylesheet" href="{{ $v('css/mapa-encarbox.css') }}">
    @endif
    <link rel="stylesheet" href="{{ $v('css/seguimiento.css') }}">
@endpush

@push('guiones')
    @if ($e['mapa'])
        <script src="{{ $v('vendor/leaflet/leaflet.js') }}" defer></script>
        <script src="{{ $v('js/mapa-encarbox.js') }}" defer></script>
    @endif
    <script type="application/json" id="seg-datos">@json($datos)</script>
    <script src="{{ $v('js/seguimiento.js') }}" defer></script>
@endpush

@section('contenido')
<section class="cabeza seg-estado seg-estado--{{ $e['clave'] }}">
    <div class="contenedor">
        <p class="seg-talon">
            <span class="seg-talon__rotulo">Paquete</span>
            <span class="seg-talon__codigo">{{ $paquete->codigo }}</span>
        </p>

        <h1>{{ $e['titulo'] }}</h1>
        <p>{{ $e['texto'] }}</p>

        @if ($e['clave'] === 'en_ruta')
            <p class="seg-en-vivo"><span class="seg-pulso" aria-hidden="true"></span> Se actualiza solo mientras va en camino</p>
        @endif

        @if ($repartidor && $repartidor['llamar'])
            <div class="acciones">
                <a class="boton" href="{{ $repartidor['llamar'] }}">
                    @include('publico.parciales.icono', ['nombre' => 'telefono'])
                    Llamar a {{ $repartidor['nombre'] }}
                </a>
                <a class="boton boton--borde" href="{{ $repartidor['whatsapp'] }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                    WhatsApp {{ $repartidor['celular'] }}
                </a>
            </div>
        @elseif ($e['oficina'])
            <div class="acciones">
                <a class="boton" href="{{ $s['mapa_url'] }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => 'pin'])
                    Ver la oficina en el mapa
                </a>
                <a class="boton boton--borde" href="https://wa.me/{{ $s['whatsapp'] }}?text={{ $llevar }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => 'camion'])
                    Prefiero que me lo lleven
                </a>
            </div>
        @endif
    </div>
</section>

<section class="seccion seg-cuerpo">
    <div @class(['contenedor', 'seg-cuerpo__rejilla', 'seg-cuerpo__rejilla--oficina' => $e['oficina']])>
        @if ($e['mapa'])
            <figure class="seg-mapa">
                <div class="seg-mapa__lienzo" data-seg-mapa role="img"
                     aria-label="Mapa: dónde va {{ $repartidor['nombre'] ?? 'el repartidor' }} y el punto de entrega"></div>
                <figcaption class="seg-mapa__pie">
                    <span class="seg-mapa__estado" data-seg-hace aria-live="polite">
                        {{ $vivo['repartidor'] ? 'Ubicación de ' . ($repartidor['nombre'] ?? 'el repartidor') . ' a las ' . $vivo['repartidor']['hora'] : 'Todavía no vemos dónde va: el mapa se actualiza solo.' }}
                    </span>
                    <span class="seg-mapa__leyenda">
                        <span class="seg-leyenda seg-leyenda--repartidor">{{ $repartidor['nombre'] ?? 'Repartidor' }}</span>
                        <span class="seg-leyenda seg-leyenda--destino">Punto de entrega</span>
                    </span>
                </figcaption>
            </figure>
        @endif

        <div class="seg-recorrido">
            <h2 class="seg-subtitulo">El recorrido de su paquete</h2>

            <ol class="seg-ruta">
                @foreach ($e['pasos'] as $paso)
                    <li class="seg-ruta__paso seg-ruta__paso--{{ $paso['estado'] }}" @if ($paso['estado'] === 'ahora') aria-current="step" @endif>
                        <span class="seg-ruta__punto" aria-hidden="true">
                            @if ($paso['estado'] === 'hecho')
                                @include('publico.parciales.icono', ['nombre' => 'visto'])
                            @elseif ($paso['estado'] === 'aviso')
                                <span class="seg-ruta__signo">!</span>
                            @endif
                        </span>
                        <span class="seg-ruta__titulo">{{ $paso['titulo'] }} <span class="solo-lectores">({{ $palabras[$paso['estado']] ?? '' }})</span></span>
                        @if ($paso['detalle'])
                            <span class="seg-ruta__detalle">{{ $paso['detalle'] }}</span>
                        @endif
                    </li>
                @endforeach
            </ol>
        </div>

        @if ($e['oficina'])
            <aside class="seg-oficina" aria-labelledby="seg-oficina-titulo">
                <h2 class="seg-subtitulo" id="seg-oficina-titulo">Dónde recogerlo</h2>
                <dl>
                    <div>
                        <dt>Dirección</dt>
                        <dd>{{ $s['direccion'] }}, Cochabamba</dd>
                    </div>
                    <div>
                        <dt>Horario</dt>
                        <dd>@foreach ($s['horarios'] as $h){{ $h['dias'] }}, {{ $h['horas'] }}@if (! $loop->last)<br>@endif @endforeach</dd>
                    </div>
                    <div>
                        <dt>Qué presentar</dt>
                        <dd>Este número de paquete y su celular. Si lo recoge otra persona, también su carnet de identidad.</dd>
                    </div>
                </dl>
                <p><a class="enlace" href="{{ route('como-llegar') }}">Cómo llegar desde el Correo</a></p>
            </aside>
        @endif
    </div>
</section>

{{-- Ya entregado: su reseña en Google (parciales/resena-google.blade.php) --}}
@if ($e['clave'] === 'entregado' && filled(config('encarbox.sitio.resenas_google')) && ! \App\Support\Demo::activo())
    <section class="seccion seg-resena">
        <div class="contenedor">
            @include('publico.parciales.resena-google', [
                'id' => 'seguimiento',
                'titulo' => '¿Cómo le fue con su paquete?',
                'texto' => 'Si quedó contento con el servicio, déjenos su reseña en Google. Toma un minuto y nos ayuda mucho.',
            ])
        </div>
    </section>
@endif

<section class="seccion seccion--papel seg-dudas">
    <div class="contenedor seg-dudas__fila">
        <div>
            <h2 class="seg-subtitulo">¿Alguna duda?</h2>
            <p>Escríbanos por WhatsApp: el mensaje ya lleva su número de paquete.</p>
        </div>
        <div class="seg-dudas__acciones">
            @foreach ($s['telefonos'] as $tel)
                <a class="boton boton--oscuro boton--chico" href="https://wa.me/591{{ $tel }}?text={{ $consulta }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                    {{ $tel }}
                </a>
            @endforeach
            <a class="enlace" href="{{ route('seguimiento') }}">Consultar otro paquete</a>
        </div>
    </div>
</section>
@endsection
