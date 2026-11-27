{{--
    Íconos del sitio, dibujados a mano con trazos simples.

    Para las redes sociales se usan dibujos genéricos (cámara, pulgar, nota, mensaje). Si en
    public/img/redes/ hay un SVG con el mismo nombre (instagram.svg, facebook.svg, tiktok.svg,
    whatsapp.svg), se usa ese en su lugar: ahí van los íconos oficiales de cada red.
--}}
@php
    $propio = public_path("img/redes/{$nombre}.svg");
    $svg = is_file($propio) ? (string) file_get_contents($propio) : '';

    // Del archivo solo interesa el dibujo: fuera la cabecera XML, los comentarios y cualquier script
    $svg = trim((string) preg_replace('/<\?xml.*?\?>|<!DOCTYPE.*?>|<!--.*?-->|<script\b.*?<\/script>/is', '', $svg));
@endphp
@if (str_starts_with($svg, '<svg'))
    <span class="icono icono--propio" aria-hidden="true">{!! $svg !!}</span>
@else
    <svg class="icono" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
        @switch($nombre)
            @case('whatsapp')
            @case('mensaje')
                <path d="M4.5 5h15A1.5 1.5 0 0 1 21 6.5v8a1.5 1.5 0 0 1-1.5 1.5H10l-4 3.5V16H4.5A1.5 1.5 0 0 1 3 14.5v-8A1.5 1.5 0 0 1 4.5 5z"/>
                <path d="M8.5 10.5h.01M12 10.5h.01M15.5 10.5h.01" stroke-width="2.4"/>
                @break
            @case('casa')
                <path d="M3.5 11.5 12 4l8.5 7.5"/>
                <path d="M6 10v9.5h12V10"/>
                <path d="M10 19.5v-5h4v5"/>
                @break
            @case('tienda')
                <path d="M4 9.5 5.5 4.5h13L20 9.5"/>
                <path d="M4 9.5a2.7 2.7 0 0 0 5.3 0 2.7 2.7 0 0 0 5.4 0 2.7 2.7 0 0 0 5.3 0"/>
                <path d="M5.5 12v7.5h13V12"/>
                @break
            @case('impresora')
                <path d="M7 8V4h10v4"/>
                <rect x="3.5" y="8" width="17" height="8" rx="1.5"/>
                <path d="M7 13.5h10V20H7z"/>
                @break
            @case('qr')
                <rect x="4" y="4" width="6" height="6" rx="1"/>
                <rect x="14" y="4" width="6" height="6" rx="1"/>
                <rect x="4" y="14" width="6" height="6" rx="1"/>
                <path d="M14 14h2.5v2.5H14zM17.5 17.5H20V20h-2.5zM14 19.9h.01M19.9 14h.01" />
                @break
            @case('play')
                <path d="M8 5.5v13l11-6.5z" fill="currentColor"/>
                @break
            @case('visto')
                <path d="m5 12.5 4.5 4.5L19 7.5"/>
                @break
            @case('instagram')
                <path d="M4 8h3l1.5-2.5h7L17 8h3a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1z"/>
                <circle cx="12" cy="13.2" r="3.4"/>
                @break
            @case('facebook')
                <path d="M7 10.5v9H4.5a1 1 0 0 1-1-1v-7a1 1 0 0 1 1-1H7z"/>
                <path d="M7 10.5 10.2 4.2a1 1 0 0 1 .9-.6c1.2 0 2.1 1 2.1 2.2V9h4.6a2 2 0 0 1 2 2.4l-1.2 6.5a2 2 0 0 1-2 1.6H7"/>
                @break
            @case('tiktok')
                <path d="M9.5 17.3V6l9-2.2v11"/>
                <circle cx="7.2" cy="17.3" r="2.3"/>
                <circle cx="16.2" cy="14.8" r="2.3"/>
                @break
            @case('reloj')
                <circle cx="12" cy="12" r="9"/>
                <path d="M12 7v5l3.2 2"/>
                @break
            @case('pin')
                <path d="M12 21s-6.5-5.6-6.5-10.5a6.5 6.5 0 0 1 13 0C18.5 15.4 12 21 12 21z"/>
                <circle cx="12" cy="10.5" r="2.3"/>
                @break
            @case('caja')
                <path d="M12 3 3.5 7.5v9L12 21l8.5-4.5v-9L12 3z"/>
                <path d="M3.5 7.5 12 12l8.5-4.5M12 12v9"/>
                @break
            @case('camion')
                <path d="M2.5 6.5h11v9h-11zM13.5 9.5h4l3 3.2v2.8h-7z"/>
                <circle cx="6.5" cy="17.6" r="1.9"/>
                <circle cx="17" cy="17.6" r="1.9"/>
                @break
            @case('escudo')
                <path d="M12 3 4.5 6v5.5c0 4.6 3.1 8.2 7.5 9.5 4.4-1.3 7.5-4.9 7.5-9.5V6L12 3z"/>
                <path d="m8.8 12 2.3 2.3 4.2-4.6"/>
                @break
            @case('flecha')
                <path d="M5 12h14m-5-5 5 5-5 5"/>
                @break
            @case('telefono')
                <path d="M7.2 3.8h2.3l1.3 3.8-1.8 1.3a11.5 11.5 0 0 0 6.1 6.1l1.3-1.8 3.8 1.3v2.3a2 2 0 0 1-2.1 2A15.6 15.6 0 0 1 5.2 5.9a2 2 0 0 1 2-2.1z"/>
                @break
            {{-- Una hoja con renglones marcados: los pedidos por traer, en la página del vendedor --}}
            @case('lista')
                <path d="M7 3.5h10A1.5 1.5 0 0 1 18.5 5v14.5A1.5 1.5 0 0 1 17 21H7a1.5 1.5 0 0 1-1.5-1.5V5A1.5 1.5 0 0 1 7 3.5z"/>
                <path d="m8.6 8.6 1 1 1.8-2M13 8.8h2.8M8.6 13.1l1 1 1.8-2M13 13.3h2.8M9 17.5h6.8"/>
                @break
            {{-- Unas barras: el resumen de cada mes --}}
            @case('grafico')
                <path d="M4 20.5h16"/>
                <path d="M6.5 20.5v-6h3v6M10.5 20.5V8.5h3v12M14.5 20.5v-9h3v9"/>
                @break
            {{-- Una campanita: los avisos en el celular del vendedor --}}
            @case('campana')
                <path d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 2h-15l1.5-2z"/>
                <path d="M10 20.5a2 2 0 0 0 4 0"/>
                @break
            {{-- Una lupa: el buscador --}}
            @case('buscar')
                <circle cx="10.5" cy="10.5" r="6"/>
                <path d="m15 15 5 5"/>
                @break
            @default
                <path d="M10 14a4 4 0 0 0 5.7 0l3-3A4 4 0 0 0 13 5.3l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3A4 4 0 0 0 11 18.7l1-1"/>
        @endswitch
    </svg>
@endif
