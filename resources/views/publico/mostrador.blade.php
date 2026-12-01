{{--
    La pantalla de la tablet del mostrador (App\Services\PantallaMostrador): pasa sola, una pantalla cada 12 a 15
    segundos, con los colores del sitio. Sin el diseño del sitio (ni menú ni pie): ocupa toda la tablet.
    La mueve public/js/mostrador.js: el avance, la pausa al tocarla, el video por partes, la pantalla siempre
    encendida y ponerse al día sola. Sin JavaScript se ve la primera.
--}}
@php
    // ?v= cambia cuando cambia el archivo, así la tablet no usa una copia vieja
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    // «Bs 10» con el número grande: el monto como lo escribe el sistema (Bs 18 o Bs 18.50), sin el «Bs»
    $monto = fn (float $bs) => substr(\App\Services\CobroDomicilio::bs($bs), 3);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#001147">
    <title>Encarbox · Mostrador</title>
    <link rel="manifest" href="{{ route('mostrador.manifiesto') }}">
    <link rel="icon" href="{{ asset('img/pwa/icono-192.png') }}">
    <link rel="preload" href="{{ asset('fonts/archivo-latin-wdth-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="{{ $v('css/mostrador.css') }}">
</head>
<body>
<main class="mo" data-mostrador data-version="{{ $version }}" data-url-version="{{ route('mostrador.version', [], false) }}"
    data-sw="{{ asset('sw-mostrador.js') }}" data-alcance="{{ route('mostrador', [], false) }}">

    {{-- Las manchas de color del fondo, que se mueven despacio --}}
    <div class="mo-fondo" aria-hidden="true"><span></span><span></span><span></span></div>

    {{-- Cuánto falta para la que sigue, como en las historias de las redes --}}
    <ol class="mo-avance" aria-hidden="true">
        @foreach ($diapositivas as $d)
            <li @if ($loop->first) class="actual" @endif style="--segundos: {{ $d['segundos'] }}s"><span></span></li>
        @endforeach
    </ol>

    @foreach ($diapositivas as $d)
        <section class="mo-diapo mo-diapo--{{ $d['tipo'] }}" data-diapositiva data-segundos="{{ $d['segundos'] }}"
            @if ($loop->first) data-activa @endif aria-hidden="{{ $loop->first ? 'false' : 'true' }}">
            @switch($d['tipo'])
                @case('domicilio')
                    <div class="mo-texto">
                        <p class="mo-etiqueta @if ($d['promocion']) mo-etiqueta--promo @endif mo-entra" style="--orden: 0">
                            {{ $d['promocion'] ? 'Promoción' : 'Entrega a domicilio' }}
                        </p>
                        <h1 class="mo-titulo mo-entra" style="--orden: 1">Se lo llevamos <em>a su casa</em></h1>
                        <p class="mo-bajada mo-entra" style="--orden: 2">Sin venir a la oficina. Más el almacenaje de su paquete.</p>
                    </div>
                    <div class="mo-visual">
                        <ul class="mo-precios" style="--tramos: {{ count($d['tramos']) }}">
                            @foreach ($d['tramos'] as $t)
                                <li class="mo-precio mo-salta" style="--orden: {{ $loop->index + 2 }}">
                                    <span class="mo-precio__tramo">{{ $t['nombre'] }}</span>
                                    @if ($t['rebajado'])
                                        <s class="mo-precio__antes">Bs {{ $monto($t['normal']) }}</s>
                                    @endif
                                    <strong class="mo-precio__ahora"><small>Bs</small>{{ $monto($t['precio']) }}</strong>
                                </li>
                            @endforeach
                        </ul>
                        <p class="mo-nota mo-entra" style="--orden: 6">Por la distancia desde nuestra oficina. Más de {{ $d['mas_lejos'] }} km, consúltenos.</p>
                    </div>
                    @break

                @case('como')
                    <div class="mo-texto">
                        <p class="mo-etiqueta mo-entra" style="--orden: 0">Es muy fácil</p>
                        <h1 class="mo-titulo mo-entra" style="--orden: 1">Pídalo desde <em>su WhatsApp</em></h1>
                        <ol class="mo-pasos">
                            <li class="mo-paso" style="--al: 0.4s"><b>1</b>Le llega nuestro aviso de su paquete</li>
                            <li class="mo-paso" style="--al: 3.4s"><b>2</b>Toque «{{ $d['botones'][0] }}»</li>
                            <li class="mo-paso" style="--al: 8.2s"><b>3</b>Mándenos su ubicación</li>
                            <li class="mo-paso" style="--al: 11s"><b>4</b>Pague con QR y se lo llevamos</li>
                        </ol>
                    </div>
                    <div class="mo-visual">
                        {{-- Un celular con el aviso de verdad, abreviado, y los botones de la plantilla --}}
                        <div class="mo-cel mo-entra" style="--orden: 1" aria-hidden="true">
                            <div class="mo-cel__barra">
                                <img src="{{ $v('img/sitio/isotipo.webp') }}" alt="" width="34" height="34">
                                <span>Encarbox<small>Avisos de paquetes</small></span>
                            </div>
                            <div class="mo-cel__chat">
                                <div class="mo-globo mo-globo--suyo" style="--al: 0.4s">
                                    <b>Tiene un paquete en Encarbox</b>
                                    Hola, María. Tienda Sol le envió un paquete y ya lo tenemos en Encarbox.
                                    <span class="mo-globo__linea">🛵 ¿Prefiere no venir? Se lo llevamos a su casa.</span>
                                    <span class="mo-globo__botones">
                                        <i class="mo-globo__elegido">{{ $d['botones'][0] }}<span class="mo-toque"></span></i>
                                        <i>{{ $d['botones'][1] }}</i>
                                    </span>
                                </div>
                                <div class="mo-globo mo-globo--mio" style="--al: 4.2s">{{ $d['botones'][0] }}</div>
                                <div class="mo-globo mo-globo--suyo" style="--al: 5.8s">
                                    Con gusto se lo llevamos. Comparta la ubicación donde desea recibirlo.
                                    <span class="mo-globo__botones"><i>📍 Enviar ubicación</i></span>
                                </div>
                                <div class="mo-globo mo-globo--mio mo-globo--ubicacion" style="--al: 8.2s">
                                    <span class="mo-mapita"></span>📍 Mi ubicación
                                </div>
                            </div>
                        </div>
                    </div>
                    @break

                @case('redes')
                    <div class="mo-texto">
                        <p class="mo-etiqueta mo-entra" style="--orden: 0">Síganos</p>
                        <h1 class="mo-titulo mo-entra" style="--orden: 1">Encarbox en <em>{{ $d['red'] }}</em></h1>
                        <p class="mo-bajada mo-entra" style="--orden: 2">Promociones, lives y novedades de Encarbox.</p>
                        @if ($d['otras'])
                            <p class="mo-otras mo-entra" style="--orden: 3">También en {{ implode(' y ', $d['otras']) }}.</p>
                        @endif
                    </div>
                    <div class="mo-visual">
                        <figure class="mo-qr mo-salta" style="--orden: 2">
                            <span class="mo-qr__codigo">{!! $d['qr'] !!}</span>
                            <figcaption>@include('publico.parciales.icono', ['nombre' => strtolower($d['red'])]) {{ $d['usuario'] ?? $d['red'] }}</figcaption>
                        </figure>
                        <p class="mo-escanee mo-entra" style="--orden: 4">@include('publico.parciales.icono', ['nombre' => 'qr']) Escanee con la cámara de su celular</p>
                    </div>
                    @break

                @case('video')
                    <div class="mo-texto">
                        <p class="mo-etiqueta mo-entra" style="--orden: 0">Así trabajamos</p>
                        <h1 class="mo-titulo mo-entra" style="--orden: 1">{{ $d['titulo'] }}@if ($d['resalte']) <em>{{ $d['resalte'] }}</em>@endif</h1>
                        <p class="mo-bajada mo-entra" style="--orden: 2">Lo recibimos, lo guardamos y se lo entregamos.</p>
                    </div>
                    <div class="mo-visual">
                        <div class="mo-video mo-entra" style="--orden: 1">
                            <video src="{{ $v($d['archivo']) }}" @if ($d['portada']) poster="{{ $v($d['portada']) }}" @endif
                                muted playsinline preload="auto" data-video></video>
                        </div>
                    </div>
                    @break

                @case('vendedores')
                    <div class="mo-texto">
                        <p class="mo-etiqueta mo-entra" style="--orden: 0">Para vendedores</p>
                        <h1 class="mo-titulo mo-entra" style="--orden: 1">¿Vende <em>por internet?</em></h1>
                        <p class="mo-bajada mo-entra" style="--orden: 2">Guardamos sus pedidos y se los entregamos a sus clientes. Pasamos a recogerlos sin costo desde {{ $d['recojo_desde'] }} pedidos.</p>
                    </div>
                    <div class="mo-visual">
                        <figure class="mo-qr mo-salta" style="--orden: 2">
                            <span class="mo-qr__codigo">{!! $d['qr'] !!}</span>
                            <figcaption>@include('publico.parciales.icono', ['nombre' => 'tienda']) {{ $d['direccion'] }}</figcaption>
                        </figure>
                        <p class="mo-escanee mo-entra" style="--orden: 4">@include('publico.parciales.icono', ['nombre' => 'qr']) Escanee y empiece hoy</p>
                    </div>
                    @break

                @case('resena')
                    <div class="mo-texto">
                        <p class="mo-etiqueta mo-entra" style="--orden: 0">Su opinión</p>
                        <h1 class="mo-titulo mo-entra" style="--orden: 1">¿Cómo <em>lo atendimos?</em></h1>
                        <p class="mo-bajada mo-entra" style="--orden: 2">Cuéntelo en Google: así más gente nos encuentra.</p>
                    </div>
                    <div class="mo-visual">
                        <figure class="mo-qr mo-salta" style="--orden: 2">
                            <span class="mo-qr__codigo">{!! $d['qr'] !!}</span>
                            <figcaption>@include('publico.parciales.icono', ['nombre' => 'mensaje']) Reseña en Google</figcaption>
                        </figure>
                        <p class="mo-escanee mo-entra" style="--orden: 4">@include('publico.parciales.icono', ['nombre' => 'qr']) Le toma menos de un minuto</p>
                    </div>
                    @break
            @endswitch
        </section>
    @endforeach

    <footer class="mo-pie">
        <span class="mo-marca"><img src="{{ $v('img/sitio/isotipo.webp') }}" alt="" width="40" height="40">ENCARBOX</span>
        <span class="mo-web">encarbox.org</span>
    </footer>

    <p class="mo-pausa" data-pausa hidden>En pausa · toque para seguir</p>
    <button class="mo-completa" type="button" data-completa hidden>Pantalla completa</button>
</main>
<script src="{{ $v('js/mostrador.js') }}" defer></script>
</body>
</html>
