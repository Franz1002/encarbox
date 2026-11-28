{{--
    Un video del sitio, parado hasta que la persona lo toca: así no gasta los datos de nadie.
    $archivo: nombre en public/video (sin .mp4). $portada: imagen en public/img/sitio. $titulo: qué muestra.
    Las dos direcciones llevan ?v= con la fecha del archivo: un video que se cambia (como el de «Cómo llegar» el 28 de
    noviembre, con el horario nuevo) no queda guardado viejo en el navegador de nadie.
--}}
@php
    $conVersion = fn (string $ruta): string => asset($ruta) . (is_file(public_path($ruta)) ? '?v=' . filemtime(public_path($ruta)) : '');
    $videoUrl = $conVersion('video/' . $archivo . '.mp4');
@endphp
<figure class="video">
    <video controls preload="none" playsinline width="720" height="1280"
        poster="{{ $conVersion('img/sitio/' . $portada) }}" aria-label="{{ $titulo }}">
        <source src="{{ $videoUrl }}" type="video/mp4">
        Su navegador no puede mostrar el video.
        <a href="{{ $videoUrl }}">Descargar el video</a>.
    </video>
    @isset($pie) <figcaption>{{ $pie }}</figcaption> @endisset
</figure>
