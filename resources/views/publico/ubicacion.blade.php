{{--
    Marcar en el mapa dónde recibir el paquete (App\Services\MarcarUbicacion, UbicacionClienteController). Le llega
    al cliente con «Marcar en el mapa» cuando se le pide la ubicación por WhatsApp. El mapa es el propio (no Mapbox:
    no gasta cargas); el pin se mueve con el dedo o tocando el mapa, y «Usar mi ubicación» lo pone donde está.
    Estilos en public/css/ubicacion.css, guion en public/js/ubicacion.js. Le habla de «usted».

    Desde el 21 de diciembre, como Yango (App\Services\CotizarDomicilio; lo pidió Franz): al mover el punto ve cuánto
    cuesta llevárselo, con la ruta; «Confirmar» cobra solo y le manda el QR por WhatsApp, y «Mejor lo recojo en la
    oficina» cancela el domicilio.
--}}
@extends('publico.layout')

@section('titulo', 'Lugar de entrega | Encarbox')
@section('descripcion', 'Marque dónde quiere recibir su paquete.')
@section('privada', '1')
{{-- Aquí se marca la casa y se paga: sin adornos de fiestas que distraigan --}}
@section('sin_fiesta', '1')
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
        {{-- Lo del precio al momento (CotizarDomicilio): antes que «cerrado», porque después de cobrar (o de elegir la
             oficina) el paquete ya no se marca --}}
        @elseif ($resultado === 'cobro_enviado')
            <h1>¡Listo! Le enviamos el QR para pagar</h1>
            <p class="ubi-listo">✓ Lo tiene en su WhatsApp, con el total a pagar.</p>
            <p>Pague con ese QR y envíenos el comprobante por el mismo chat. Al confirmar el pago le diremos qué día se lo llevamos.</p>
        @elseif ($resultado === 'cobro_sin_enviar' || $resultado === 'coordinar')
            <h1>¡Listo! Guardamos su lugar de entrega</h1>
            <p>{{ $resultado === 'coordinar' ? 'Ese lugar queda fuera de nuestras zonas de entrega: le escribiremos por WhatsApp para coordinar.' : 'En un momento le enviaremos por WhatsApp el QR para pagar.' }}</p>
        @elseif ($resultado === 'sin_costo')
            <h1>¡Listo! Su entrega ya está confirmada</h1>
            <p>No tiene nada que pagar. Le avisaremos por WhatsApp qué día se lo llevamos.</p>
        @elseif ($resultado === 'oficina')
            <h1>Lo esperamos en la oficina</h1>
            {{-- La dirección y el horario de la sucursal del paquete (21 de diciembre) --}}
            @php
                [$direccionOficina, $horarioOficina] = \App\Services\Sucursales::conDatosDe($paquete->sucursal_id ?? null, fn (): array => [config('encarbox.sitio.direccion'), config('encarbox.sitio.horario')]);
            @endphp
            <p>Puede recoger su paquete en {{ $direccionOficina }}, {{ $horarioOficina }}. Solo diga su número de paquete y su celular.</p>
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
        @else
            <h1>¿Dónde le llevamos su paquete?</h1>
            <p>Mueva el punto hasta su casa o toque «Usar mi ubicación»: verá al momento cuánto cuesta llevárselo. Si le conviene, escriba una referencia y confirme.</p>
        @endif

        {{-- En la demo, lo que le llegaría por WhatsApp (sea cual sea el resultado) --}}
        @if ($demoWhatsapp !== [])
            <div class="ubi-demo">
                <p class="ubi-demo__titulo">Demo · Esto le llegaría por WhatsApp</p>
                @foreach ($demoWhatsapp as $texto)
                    <p class="ubi-demo__mensaje">{!! nl2br(e($texto)) !!}</p>
                @endforeach
            </div>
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

            {{-- El precio al momento (CotizarDomicilio): lo llena el guion al mover el punto --}}
            <div class="ubi-precio" data-ubi-precio aria-live="polite" hidden>
                <p class="ubi-precio__rotulo">Costo de la entrega</p>
                <p class="ubi-precio__monto" data-ubi-precio-monto>…</p>
                <p class="ubi-precio__detalle" data-ubi-precio-detalle></p>
            </div>

            <div class="seg-campo">
                <label for="ubi-referencia">Referencia del lugar</label>
                <textarea id="ubi-referencia" name="referencia" rows="3" maxlength="{{ \App\Services\MarcarUbicacion::LARGO_REFERENCIA }}"
                          placeholder="Por ejemplo: casa de dos pisos, portón negro, frente a la tienda"
                          @error('referencia') aria-invalid="true" @enderror>{{ old('referencia', $referencia) }}</textarea>
                @error('referencia')
                    <p class="seg-campo__error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <button type="submit" class="boton ubi-confirmar" data-ubi-confirmar>Confirmar la entrega</button>
            {{-- Si no le conviene el precio: lo recoge en la oficina y el domicilio se cancela --}}
            <button type="submit" name="accion" value="oficina" class="boton boton--borde ubi-oficina" formnovalidate data-ubi-oficina>
                Mejor lo recojo en la oficina
            </button>
            <p class="ubi-nota">Al confirmar le enviamos por WhatsApp el QR para pagar. Su lugar solo lo usamos para llevarle su paquete.</p>
        </form>
    </div>
</section>
@endif
@endsection
