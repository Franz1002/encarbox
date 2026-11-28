@extends('publico.layout')

@section('titulo', 'Cómo llegar a Encarbox, calle Colombia #235, Cochabamba')
@section('descripcion', 'La oficina de encomiendas de Encarbox está en la calle Colombia #235, entre Baptista y España, a dos cuadras del Correo de Cochabamba.')

@section('contenido')
@php
    $s = config('encarbox.sitio');
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
@endphp

<section class="cabeza cabeza--video">
    <div class="contenedor mitades mitades--video">
        <div>
            <h1>Cómo llegar <span class="cabeza__sub">A nuestra oficina de encomiendas, en el centro de Cochabamba</span></h1>
            <p>{{ $s['direccion'] }}, Cochabamba. A dos cuadras del Correo.</p>

            <ol class="camino">
                <li><span>Sal del Correo</span> por la avenida Heroínas.</li>
                <li><span>Sube por la avenida Ayacucho</span> una cuadra.</li>
                <li><span>Gira a la derecha</span> en la calle Colombia.</li>
                <li><span>Cruza la calle Baptista.</span> Estamos a media cuadra, con el letrero azul.</li>
            </ol>

            <div class="acciones">
                <a class="boton" href="{{ $s['mapa_url'] }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => 'pin'])
                    Abrir en Google Maps
                </a>
            </div>
        </div>
        @include('publico.parciales.video', [
            'archivo' => 'como-llegar',
            'portada' => 'video-como-llegar.webp',
            'titulo' => 'Video: cómo llegar a la oficina de Encarbox desde el Correo',
            'pie' => 'El camino desde el Correo, en medio minuto.',
        ])
    </div>
</section>

<section class="seccion">
    <div class="contenedor ubicacion">
        <div data-aparece>
            <header class="seccion__titulo">
                <h2>Dónde estamos</h2>
                <p>Busca el letrero azul de Encarbox sobre la calle Colombia.</p>
            </header>

            <dl class="contacto">
                <div>
                    <dt>Dirección</dt>
                    <dd>{{ $s['direccion'] }}</dd>
                </div>
                <div>
                    <dt>Horario de atención</dt>
                    <dd>@foreach ($s['horarios'] as $h){{ $h['dias'] }}, {{ $h['horas'] }}@if (! $loop->last)<br>@endif @endforeach</dd>
                </div>
                <div>
                    <dt>WhatsApp</dt>
                    <dd>
                        @foreach ($s['telefonos'] as $tel)
                            <a class="enlace" href="https://wa.me/591{{ $tel }}" target="_blank" rel="noopener">{{ $tel }}</a>@if (! $loop->last) y @endif
                        @endforeach
                    </dd>
                </div>
            </dl>

            <figure class="foto foto--ancha">
                <img src="{{ $v('img/sitio/oficina.webp') }}" width="740" height="900" loading="lazy"
                    alt="El frente de la oficina de Encarbox sobre la calle Colombia, con su letrero azul.">
            </figure>
        </div>

        <figure class="mapa" data-aparece>
            <a href="{{ $s['mapa_url'] }}" target="_blank" rel="noopener" aria-label="Abrir la ubicación de Encarbox en Google Maps">
                <img src="{{ $v('img/sitio/mapa-oficina.webp') }}" alt="Mapa del centro de Cochabamba: la oficina de Encarbox está sobre la calle Colombia, una cuadra al norte de la avenida Heroínas y cerca de la plaza Colón."
                     width="1200" height="800" loading="lazy">
            </a>
            <figcaption>
                Mapa: <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">© OpenStreetMap</a>
                y <a href="https://openmaptiles.org/" target="_blank" rel="noopener">© OpenMapTiles</a>
            </figcaption>
        </figure>
    </div>
</section>

@include('publico.parciales.llamado', [
    'frase' => '¿No puedes venir?',
    'texto' => 'Pide que te lo llevemos a tu casa. Te decimos el costo por WhatsApp.',
    'mensaje' => 'Hola, quisiera que me lleven un paquete a domicilio.',
    'boton' => 'Pedir entrega a domicilio',
])
@endsection
