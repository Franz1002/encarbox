{{--
    Marcar en el mapa dónde recibir el paquete (App\Services\MarcarUbicacion, UbicacionClienteController). Le llega
    al cliente con «Marcar en el mapa» cuando se le pide la ubicación por WhatsApp. El mapa es el propio (no Mapbox:
    no gasta cargas); el pin se mueve con el dedo o tocando el mapa, y «Usar mi ubicación» lo pone donde está.
    Estilos en public/css/ubicacion.css, guion en public/js/ubicacion.js. Le habla de «usted».
--}}
@extends('publico.layout')

@section('titulo', 'Lugar de entrega | Encarbox')
@section('descripcion', 'Marque dónde quiere recibir su paquete.')
@section('privada', '1')
@if ($paquete)
    @section('whatsapp_texto', 'Hola, consulto por la entrega de mi paquete ' . $paquete->codigo . '.')
@endif

@php
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    $resultado = session('ubicacion_resultado');
    $porWhatsapp = (bool) session('ubicacion_whatsapp');
    $demoWhatsapp = (array) session('ubicacion_demo', []);
    $s = config('encarbox.sitio');
    $hablar = $paquete ? 'https://wa.me/' . $s['whatsapp'] . '?text=' . rawurlencode('Hola, quiero cambiar el lugar de entrega de mi paquete ' . $paquete->codigo . '.') : null;
    $punto = old('lat') && old('lng') ? ['lat' => (float) old('lat'), 'lng' => (float) old('lng')] : $punto;
@endphp

@push('cabeza')
    <meta name="robots" content="noindex, nofollow">
    @if ($modo === 'marcar')
        <link rel="stylesheet" href="{{ $v('vendor/leaflet/leaflet.css') }}">
        <link rel="stylesheet" href="{{ $v('css/mapa-encarbox.css') }}">
    @endif
    <link rel="stylesheet" href="{{ $v('css/seguimiento.css') }}">
    <link rel="stylesheet" href="{{ $v('css/ubicacion.css') }}">
@endpush

@if ($modo === 'marcar')
    @push('guiones')
        @if ($mapbox)
            {{-- El mapa de Mapbox (solo las calles), si está en uso: mapa-encarbox.js lo lee al crear el mapa --}}
            <script>window.EncarboxMapbox = @js($mapbox);</script>
        @endif
        <script src="{{ $v('vendor/leaflet/leaflet.js') }}" defer></script>
        <script src="{{ $v('js/mapa-encarbox.js') }}" defer></script>
        <script type="application/json" id="ubi-datos">@json(['oficina' => config('encarbox.oficina'), 'punto' => $punto])</script>
        <script src="{{ $v('js/ubicacion.js') }}" defer></script>
    @endpush
@endif

@section('contenido')
<section class="cabeza seg-estado">
    <div class="contenedor">
        @if ($paquete)
            <p class="seg-talon">
                <span class="seg-talon__rotulo">Paquete</span>
                <span class="seg-talon__codigo">{{ $paquete->codigo }}</span>
            </p>
        @endif

        @if ($modo === 'vencido')
            <h1>Este enlace ya no sirve</h1>
            <p>Venció o está incompleto. Escríbanos por WhatsApp y le enviamos uno nuevo.</p>
        @elseif ($modo === 'cerrado')
            <h1>Su lugar de entrega ya está guardado</h1>
            <p>Ya le enviamos el costo de la entrega, o su paquete ya no espera en la oficina. Si necesita cambiar el lugar, escríbanos por WhatsApp.</p>
            <div class="acciones">
                <a class="boton" href="{{ $hablar }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                    Escribirnos por WhatsApp
                </a>
            </div>
        @elseif ($resultado === 'no_se_puede')
            <h1>No pudimos cambiarlo</h1>
            <p>Mientras marcaba el lugar, le enviamos el costo de la entrega. Si necesita cambiar el lugar, escríbanos por WhatsApp.</p>
        @elseif ($resultado)
            <h1>{{ $resultado === 'pedido' ? '¡Listo! Guardamos su lugar de entrega' : '¡Listo! Cambiamos su lugar de entrega' }}</h1>
            @if ($porWhatsapp)
                <p class="ubi-listo">✓ También se lo confirmamos en su WhatsApp, con el lugar marcado.</p>
            @endif
            <p>Antes de la entrega le confirmaremos el costo por WhatsApp. Si se equivocó, puede mover el punto y guardarlo otra vez.</p>
            @if ($demoWhatsapp !== [])
                <div class="ubi-demo">
                    <p class="ubi-demo__titulo">Demo · Esto le llegaría por WhatsApp</p>
                    @foreach ($demoWhatsapp as $texto)
                        <p class="ubi-demo__mensaje">{!! nl2br(e($texto)) !!}</p>
                    @endforeach
                </div>
            @endif
        @else
            <h1>¿Dónde le llevamos su paquete?</h1>
            <p>Mueva el punto hasta su casa o toque «Usar mi ubicación». Después escriba una referencia y confirme.</p>
        @endif
    </div>
</section>

@if ($modo === 'marcar')
<section class="seccion ubi-cuerpo">
    <div class="contenedor">
        <form class="seg-form ubi-form" method="POST" action="{{ request()->getRequestUri() }}" data-ubi-form novalidate>
            @csrf
            <input type="hidden" name="lat" value="{{ $punto['lat'] ?? '' }}" data-ubi-lat>
            <input type="hidden" name="lng" value="{{ $punto['lng'] ?? '' }}" data-ubi-lng>

            <div class="ubi-mapa">
                <div class="ubi-mapa__marco">
                    <div class="ubi-mapa__lienzo" data-ubi-mapa role="application" aria-label="Mapa para marcar dónde recibir su paquete"></div>
                    <button type="button" class="boton boton--borde ubi-gps" data-ubi-gps>
                        @include('publico.parciales.icono', ['nombre' => 'pin'])
                        Usar mi ubicación
                    </button>
                </div>
                <p class="ubi-mapa__ayuda" data-ubi-ayuda aria-live="polite">
                    {{ $punto ? 'Este es el lugar guardado. Arrastre el punto o toque el mapa para cambiarlo.' : 'Toque el mapa donde quiere recibir su paquete.' }}
                </p>
            </div>
            @error('lugar')
                <p class="seg-campo__error ubi-error" role="alert">{{ $message }}</p>
            @enderror

            <div class="seg-campo">
                <label for="ubi-referencia">Referencia del lugar</label>
                <textarea id="ubi-referencia" name="referencia" rows="3" maxlength="{{ \App\Services\MarcarUbicacion::LARGO_REFERENCIA }}"
                          placeholder="Por ejemplo: casa de dos pisos, portón negro, frente a la tienda"
                          @error('referencia') aria-invalid="true" @enderror>{{ old('referencia', $referencia) }}</textarea>
                @error('referencia')
                    <p class="seg-campo__error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <button type="submit" class="boton ubi-confirmar" data-ubi-confirmar>
                {{ $punto ? 'Guardar el lugar' : 'Confirmar el lugar' }}
            </button>
            <p class="ubi-nota">Solo lo usamos para llevarle su paquete.</p>
        </form>
    </div>
</section>
@endif
@endsection
