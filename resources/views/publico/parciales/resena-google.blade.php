{{--
    MUESTRA (todavía no aprobada): el pedido de reseña en Google, en el seguimiento de un paquete entregado y en la
    página del vendedor. $titulo y $texto cambian según la página; el enlace es el de la ficha de Google de Encarbox.
--}}
<aside class="resena" aria-labelledby="resena-titulo-{{ $id ?? 'x' }}">
    <p class="resena__estrellas" aria-hidden="true">★★★★★</p>
    <h2 class="resena__titulo" id="resena-titulo-{{ $id ?? 'x' }}">{{ $titulo }}</h2>
    <p class="resena__texto">{{ $texto }}</p>
    <a class="boton boton--chico resena__boton" href="{{ config('encarbox.sitio.resenas_google', '#') }}" target="_blank" rel="noopener">
        Dejar mi reseña en Google
    </a>
</aside>
