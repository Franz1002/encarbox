{{--
    Un video del sitio, parado hasta que la persona lo toca: así no gasta los datos de nadie.
    $archivo: nombre en public/video (sin .mp4). $portada: imagen en public/img/sitio. $titulo: qué muestra.
--}}
<figure class="video">
    <video controls preload="none" playsinline width="720" height="1280"
        poster="{{ asset('img/sitio/' . $portada) }}" aria-label="{{ $titulo }}">
        <source src="{{ asset('video/' . $archivo . '.mp4') }}" type="video/mp4">
        Su navegador no puede mostrar el video.
        <a href="{{ asset('video/' . $archivo . '.mp4') }}">Descargar el video</a>.
    </video>
    @isset($pie) <figcaption>{{ $pie }}</figcaption> @endisset
</figure>
