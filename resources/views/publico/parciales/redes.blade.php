{{--
    Redes sociales y WhatsApp, siempre a la vista: en pantallas grandes van en una columna
    pegada al borde derecho. En el celular, desde el 22 de diciembre, solo WhatsApp, en un botón
    redondo en la esquina: la barra del medio tapaba textos y botones. Las redes están en el pie.

    Las direcciones salen de config/encarbox.php (SITIO_INSTAGRAM, SITIO_FACEBOOK y SITIO_TIKTOK
    en el .env). Una red sin dirección no aparece. WhatsApp va siempre.
--}}
@php
    $s = config('encarbox.sitio');
    $enlaces = array_filter($s['redes'] ?? []) + ['WhatsApp' => 'https://wa.me/' . $s['whatsapp']];
@endphp
<nav class="redes" aria-label="Redes sociales y WhatsApp">
    <ul>
        @foreach ($enlaces as $nombre => $url)
            @php $clave = \Illuminate\Support\Str::slug($nombre); @endphp
            <li @class(['redes__item--whatsapp' => $clave === 'whatsapp'])>
                <a class="redes__boton redes__boton--{{ $clave }}" href="{{ $url }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => $clave])
                    <span class="redes__nombre">{{ $nombre }}</span>
                </a>
            </li>
        @endforeach
    </ul>
</nav>
