{{--
    El simulador del chat de WhatsApp para grabar videos (App\Services\SimuladorChat): en el celular se ve como el chat
    de Encarbox en el WhatsApp de un cliente. Lo mueve public/js/simulador.js: llega el aviso y, al tocar como cliente,
    cada respuesta, con los textos de verdad ($guion). Nada se guarda ni sale del celular.
    Para otra toma: mantener apretado «Encarbox» arriba (o tocar ⋮) y «Volver a empezar».
--}}
@php
    // ?v= cambia cuando cambia el archivo, así el celular no usa una copia vieja
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#ffffff">
    <title>Encarbox</title>
    <link rel="manifest" href="{{ route('simulador.manifiesto') }}">
    <link rel="icon" href="{{ asset('img/pwa/icono-192.png') }}">
    <link rel="stylesheet" href="{{ $v('css/simulador.css') }}">
    {{-- El mapa de la ubicación se usa recién al enviarla: que ya esté, aunque se grabe sin internet --}}
    <link rel="preload" href="{{ asset('img/sitio/mapa-oficina.webp') }}" as="image">
</head>
<body>
<div class="sim" data-simulador data-sw="{{ asset('sw-simulador.js') }}" data-alcance="{{ route('simulador', [], false) }}">

    <header class="sim-cabecera">
        <button type="button" class="sim-icono" aria-label="Atrás">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12H5M11 5l-7 7 7 7" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </button>
        <img class="sim-avatar" src="{{ asset('img/pwa/icono-192.png') }}" alt="" width="40" height="40">
        {{-- Mantenerlo apretado abre el menú del simulador (para otra toma) --}}
        <div class="sim-quien" data-menu-largo>
            <strong>Encarbox</strong>
            <span>Cuenta de empresa</span>
        </div>
        <button type="button" class="sim-icono" aria-label="Videollamada">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2.5" y="6.5" width="13" height="11" rx="2.5" fill="none" stroke="currentColor" stroke-width="1.9"/><path d="M15.5 10.4l5.2-3v9.2l-5.2-3z" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linejoin="round"/></svg>
        </button>
        <button type="button" class="sim-icono" aria-label="Llamar">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7.2 3.5h-2a1.5 1.5 0 0 0-1.5 1.6C4.3 13.7 10.3 19.7 18.9 20.3a1.5 1.5 0 0 0 1.6-1.5v-2a1.5 1.5 0 0 0-1.2-1.5l-3-.6a1.5 1.5 0 0 0-1.4.4l-1.3 1.3a12 12 0 0 1-5-5l1.3-1.3a1.5 1.5 0 0 0 .4-1.4l-.6-3a1.5 1.5 0 0 0-1.5-1.2z" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linejoin="round"/></svg>
        </button>
        <button type="button" class="sim-icono" data-abrir-menu aria-label="Más opciones">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="5.5" r="1.9" fill="currentColor"/><circle cx="12" cy="12" r="1.9" fill="currentColor"/><circle cx="12" cy="18.5" r="1.9" fill="currentColor"/></svg>
        </button>
    </header>

    <main class="sim-chat" data-chat>
        <div class="sim-lista" data-lista aria-live="polite"></div>
    </main>

    <form class="sim-barra" data-barra autocomplete="off">
        <div class="sim-entrada">
            <button type="button" class="sim-icono sim-icono--chico" aria-label="Emoji">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/><circle cx="9" cy="10" r="1.2" fill="currentColor"/><circle cx="15" cy="10" r="1.2" fill="currentColor"/><path d="M8 14.2c1 1.6 2.4 2.4 4 2.4s3-.8 4-2.4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
            </button>
            <input type="text" data-texto placeholder="Mensaje" enterkeyhint="send" autocapitalize="sentences" maxlength="500" aria-label="Mensaje">
            <button type="button" class="sim-icono sim-icono--chico" data-adjuntar aria-label="Adjuntar">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.5 11.3l-8.2 8.2a5.2 5.2 0 0 1-7.4-7.4l8.6-8.6a3.5 3.5 0 0 1 4.9 4.9l-8.4 8.4a1.8 1.8 0 0 1-2.5-2.5l7.6-7.6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" transform="rotate(10 12 12)"/></svg>
            </button>
            <button type="button" class="sim-icono sim-icono--chico" data-camara aria-label="Cámara">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4.5 7.5h3l1.6-2.3h5.8l1.6 2.3h3a1.5 1.5 0 0 1 1.5 1.5v9a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 18V9a1.5 1.5 0 0 1 1.5-1.5z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="13.2" r="3.4" fill="none" stroke="currentColor" stroke-width="1.8"/></svg>
            </button>
        </div>
        <button type="submit" class="sim-enviar" data-enviar aria-label="Enviar">
            <svg class="sim-enviar__mic" viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="3" width="6" height="11.5" rx="3" fill="currentColor"/><path d="M5.8 11.5a6.2 6.2 0 0 0 12.4 0M12 17.7V21" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/></svg>
            <svg class="sim-enviar__flecha" viewBox="0 0 24 24" aria-hidden="true"><path d="M3.4 20.4l17.9-8.1a.4.4 0 0 0 0-.7L3.4 3.6a.4.4 0 0 0-.6.5L5 10.6l9 1.4-9 1.4-2.2 6.5a.4.4 0 0 0 .6.5z" fill="currentColor"/></svg>
        </button>
    </form>

    {{-- ── Lo que se abre encima ───────────────────────────────────────────────────────────────────────── --}}

    {{-- «Enviar ubicación» --}}
    <section class="sim-pantalla" data-pantalla="ubicacion" hidden>
        <header class="sim-pantalla__cabeza">
            <button type="button" class="sim-icono" data-cerrar aria-label="Atrás">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12H5M11 5l-7 7 7 7" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
            <strong>Enviar ubicación</strong>
        </header>
        <div class="sim-ubicacion__mapa" aria-hidden="true">
            <span class="sim-punto"></span>
        </div>
        <div class="sim-ubicacion__filas">
            <div class="sim-fila sim-fila--apagada">
                <span class="sim-fila__icono sim-fila__icono--vivo">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="2.6" fill="currentColor"/><path d="M7.8 7.8a6 6 0 0 0 0 8.4M16.2 7.8a6 6 0 0 1 0 8.4M5 5a10 10 0 0 0 0 14M19 5a10 10 0 0 1 0 14" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </span>
                <span class="sim-fila__texto"><b>Compartir ubicación en tiempo real</b></span>
            </div>
            <button type="button" class="sim-fila" data-enviar-ubicacion>
                <span class="sim-fila__icono">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2.5a7 7 0 0 0-7 7c0 5.2 7 12 7 12s7-6.8 7-12a7 7 0 0 0-7-7z" fill="currentColor"/><circle cx="12" cy="9.5" r="2.6" fill="#fff"/></svg>
                </span>
                <span class="sim-fila__texto"><b>Enviar tu ubicación actual</b><small>Precisión de 8 metros</small></span>
            </button>
        </div>
    </section>

    {{-- El 📎: solo Galería, Cámara y Ubicación hacen algo --}}
    <div class="sim-hoja" data-pantalla="adjuntar" hidden>
        <div class="sim-hoja__fondo" data-cerrar></div>
        <div class="sim-hoja__caja">
            <div class="sim-adjuntar">
                @foreach ([
                    ['Galería', 'galeria', '#2f80ed', '<rect x="4" y="5" width="16" height="14" rx="2.5" fill="none" stroke="#fff" stroke-width="1.9"/><circle cx="9" cy="10" r="1.7" fill="#fff"/><path d="M5 17l4.6-4.6 3.2 3.2 2.4-2.4L19 17" fill="none" stroke="#fff" stroke-width="1.9" stroke-linejoin="round"/>'],
                    ['Cámara', 'galeria', '#e5466f', '<path d="M5 8h2.8l1.5-2.2h5.4L16.2 8H19a1.4 1.4 0 0 1 1.4 1.4v8.2A1.4 1.4 0 0 1 19 19H5a1.4 1.4 0 0 1-1.4-1.4V9.4A1.4 1.4 0 0 1 5 8z" fill="none" stroke="#fff" stroke-width="1.9" stroke-linejoin="round"/><circle cx="12" cy="13.3" r="3.1" fill="none" stroke="#fff" stroke-width="1.9"/>'],
                    ['Ubicación', 'ubicacion', '#1fa463', '<path d="M12 3.5a6.3 6.3 0 0 0-6.3 6.3c0 4.7 6.3 10.7 6.3 10.7s6.3-6 6.3-10.7A6.3 6.3 0 0 0 12 3.5z" fill="none" stroke="#fff" stroke-width="1.9"/><circle cx="12" cy="9.8" r="2.2" fill="#fff"/>'],
                    ['Contacto', '', '#1aa1e0', '<circle cx="12" cy="9" r="3.4" fill="none" stroke="#fff" stroke-width="1.9"/><path d="M5.5 19.5c.8-3.3 3.4-5 6.5-5s5.7 1.7 6.5 5" fill="none" stroke="#fff" stroke-width="1.9" stroke-linecap="round"/>'],
                    ['Documento', '', '#7b61ff', '<path d="M7 3.8h6.5L18 8.3v11a1.2 1.2 0 0 1-1.2 1.2H7a1.2 1.2 0 0 1-1.2-1.2V5A1.2 1.2 0 0 1 7 3.8z" fill="none" stroke="#fff" stroke-width="1.9" stroke-linejoin="round"/><path d="M13.3 4v4.5H18M8.8 13h6.4M8.8 16.3h4.4" fill="none" stroke="#fff" stroke-width="1.9" stroke-linecap="round"/>'],
                    ['Audio', '', '#f26b1d', '<path d="M9.5 17.5V6.2l9-1.7v11.3" fill="none" stroke="#fff" stroke-width="1.9" stroke-linejoin="round"/><circle cx="7.3" cy="17.5" r="2.3" fill="none" stroke="#fff" stroke-width="1.9"/><circle cx="16.3" cy="15.8" r="2.3" fill="none" stroke="#fff" stroke-width="1.9"/>'],
                ] as [$nombre, $accion, $color, $icono])
                    <button type="button" class="sim-adjuntar__boton" @if ($accion) data-adjuntar-accion="{{ $accion }}" @endif>
                        <span class="sim-adjuntar__icono" style="--color: {{ $color }}"><svg viewBox="0 0 24 24" aria-hidden="true">{!! $icono !!}</svg></span>
                        <span>{{ $nombre }}</span>
                    </button>
                @endforeach
            </div>
        </div>
    </div>

    {{-- La galería: el comprobante de ejemplo primero, después fotos del sitio --}}
    <section class="sim-pantalla sim-pantalla--galeria" data-pantalla="galeria" hidden>
        <header class="sim-pantalla__cabeza">
            <button type="button" class="sim-icono" data-cerrar aria-label="Atrás">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12H5M11 5l-7 7 7 7" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
            <strong>Recientes</strong>
        </header>
        <div class="sim-galeria">
            <button type="button" class="sim-galeria__foto" data-foto="comprobante" aria-label="Comprobante"></button>
            @foreach (['img/sitio/oficina.webp', 'img/sitio/recojo.webp', 'img/sitio/polo.webp', 'img/sitio/video-operacion.webp', 'img/sitio/video-como-llegar.webp'] as $foto)
                <button type="button" class="sim-galeria__foto" data-foto="{{ asset($foto) }}" aria-label="Foto">
                    <img src="{{ asset($foto) }}" alt="">
                </button>
            @endforeach
        </div>
    </section>

    {{-- La foto elegida, antes de enviarla --}}
    <section class="sim-pantalla sim-pantalla--previa" data-pantalla="previa" hidden>
        <header class="sim-previa__cabeza">
            <button type="button" class="sim-icono" data-cerrar aria-label="Cerrar">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round"/></svg>
            </button>
        </header>
        <div class="sim-previa__foto" data-previa></div>
        <div class="sim-previa__pie">
            <div class="sim-previa__comentario">Añade un comentario…</div>
            <div class="sim-previa__abajo">
                <span class="sim-previa__para">Encarbox</span>
                <button type="button" class="sim-enviar sim-enviar--previa" data-enviar-foto aria-label="Enviar">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3.4 20.4l17.9-8.1a.4.4 0 0 0 0-.7L3.4 3.6a.4.4 0 0 0-.6.5L5 10.6l9 1.4-9 1.4-2.2 6.5a.4.4 0 0 0 .6.5z" fill="currentColor"/></svg>
                </button>
            </div>
        </div>
    </section>

    {{-- El menú del simulador (no es de WhatsApp): otra toma, el sonido y el precio que va a salir --}}
    <div class="sim-hoja sim-hoja--menu" data-pantalla="menu" hidden>
        <div class="sim-hoja__fondo" data-cerrar></div>
        <div class="sim-menu" role="dialog" aria-label="Simulador">
            <p class="sim-menu__titulo">Simulador para grabar</p>
            <button type="button" class="sim-menu__boton" data-reiniciar>Volver a empezar</button>
            <label class="sim-menu__sonido"><input type="checkbox" data-sonido checked> Sonido de los mensajes</label>
            <p class="sim-menu__precio" data-precio></p>
            <p class="sim-menu__nota">Nada se guarda ni se le envía a nadie. Para otra toma, mantén apretado «Encarbox» arriba.</p>
        </div>
    </div>

    {{-- La primera vez: para qué es y cómo se usa --}}
    <div class="sim-hoja sim-hoja--ayuda" data-pantalla="ayuda" hidden>
        <div class="sim-hoja__fondo"></div>
        <div class="sim-menu sim-menu--ayuda" role="dialog" aria-label="Simulador para grabar">
            <p class="sim-menu__titulo">Simulador para grabar videos</p>
            <ul class="sim-menu__lista">
                <li>Tócalo como lo haría un cliente: «Quiero domicilio» o «Recoger en oficina».</li>
                <li>Los mensajes son los de verdad, con un paquete de ejemplo. Lo que mandaría el personal (el cobro y el pago confirmado) llega solo, a los pocos segundos.</li>
                <li>Nada se guarda ni se le envía a nadie.</li>
                <li>Para otra toma: mantén apretado «Encarbox» arriba (o toca ⋮) y «Volver a empezar».</li>
            </ul>
            <p class="sim-menu__precio" data-precio></p>
            <button type="button" class="sim-menu__boton sim-menu__boton--lleno" data-empezar>Empezar</button>
        </div>
    </div>
</div>

{{-- ── Lo que el guion copia en el chat ───────────────────────────────────────────────────────────────────── --}}

{{-- El comienzo del ticket en PDF del aviso (resources/views/pdf/ticket.blade.php), como su vista previa --}}
<template data-plantilla="ticket">
    <div class="sim-tk">
        <div class="sim-tk__cabeza"><img src="{{ asset('img/logo-documentos.png') }}" alt=""><span>Comprobante de encomienda</span></div>
        <div class="sim-tk__codigo"><small>Código de recojo</small><b>{{ $guion['codigo'] }}</b></div>
        <div class="sim-tk__fila"><span>Remitente</span><b>{{ $guion['remitente'] }}</b></div>
        <div class="sim-tk__fila"><span>Destinatario</span><b>{{ $guion['destinatario'] }}</b></div>
    </div>
</template>

{{-- El QR del cobro: uno de ejemplo, que lleva al sitio, y lo dice --}}
<template data-plantilla="qr">
    <div class="sim-qr">
        <span class="sim-qr__marca"><img src="{{ asset('img/pwa/icono-192.png') }}" alt="">Encarbox</span>
        <span class="sim-qr__codigo">{!! \App\Services\PantallaMostrador::qr(route('inicio')) !!}</span>
        <span class="sim-qr__monto">{{ $guion['precio']['total'] }}</span>
        <span class="sim-qr__ejemplo">QR de ejemplo</span>
    </div>
</template>

{{-- El comprobante que «paga» el cliente: dice que es de ejemplo, sin banco ni cuenta de verdad. Abajo a la derecha
     queda vacío: ahí va la hora del mensaje. La fecha la pone el guion, con la hora del celular, como la del chat --}}
<template data-plantilla="comprobante">
    <svg class="sim-comprobante" viewBox="0 0 360 480" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Comprobante de ejemplo" preserveAspectRatio="xMidYMin slice">
        <rect width="360" height="480" fill="#f3f5f8"/>
        <rect width="360" height="92" fill="#14532d"/>
        <text x="180" y="38" text-anchor="middle" fill="#ffffff" font-size="18" font-weight="700">Banca móvil</text>
        <text x="180" y="62" text-anchor="middle" fill="#bbf7d0" font-size="12.5">Comprobante de ejemplo</text>
        <rect x="18" y="76" width="324" height="350" rx="16" fill="#ffffff"/>
        <circle cx="180" cy="122" r="25" fill="#1fa463"/>
        <path d="M168 122l8.5 8.5 16-17" fill="none" stroke="#ffffff" stroke-width="5.5" stroke-linecap="round" stroke-linejoin="round"/>
        <text x="180" y="176" text-anchor="middle" fill="#1f2937" font-size="16" font-weight="700">Transferencia exitosa</text>
        <text x="180" y="216" text-anchor="middle" fill="#111827" font-size="32" font-weight="700">Bs {{ number_format($guion['total'], 2) }}</text>
        @foreach ([['Para', 'Encarbox'], ['De', $guion['destinatario']], ['Fecha', '__FECHA__'], ['Glosa', $guion['codigo']], ['Operación', '000000 (ejemplo)']] as $i => [$etiqueta, $valor])
            <text x="40" y="{{ 258 + $i * 30 }}" fill="#6b7280" font-size="13">{{ $etiqueta }}</text>
            <text x="320" y="{{ 258 + $i * 30 }}" text-anchor="end" fill="#111827" font-size="13" font-weight="700">{{ $valor }}</text>
        @endforeach
        <rect x="70" y="392" width="220" height="24" rx="12" fill="#fef3c7"/>
        <text x="180" y="408.5" text-anchor="middle" fill="#92400e" font-size="11.5" font-weight="700">EJEMPLO · No es un pago real</text>
    </svg>
</template>

<script type="application/json" data-guion>@json($guion)</script>
<script src="{{ $v('js/simulador.js') }}" defer></script>
</body>
</html>
