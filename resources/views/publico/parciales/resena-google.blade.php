{{--
    «Dejar mi reseña en Google» (27 de noviembre, a pedido de Franz, para juntar reseñas en la ficha de Encarbox en
    Google Maps): un recuadro con el enlace que abre la ventana de calificar y escribir la reseña. Va en el seguimiento
    de un paquete ya entregado (seguimiento-paquete.blade.php) y en la página del vendedor, al final de «Mis paquetes»,
    si ya tiene alguno entregado (vendedor.blade.php). No envía nada ni anota nada: está ahí para quien quiera.
    Sin el enlace (encarbox.sitio.resenas_google) o en la demo, no sale: ahí nadie tiene que calificar la ficha de verdad.
    $titulo y $texto cambian según la página; $id distingue el título para el lector de pantalla.
--}}
@php($enlaceResena = \App\Support\Demo::activo() ? '' : (string) config('encarbox.sitio.resenas_google'))
@if ($enlaceResena !== '')
    <aside class="resena" aria-labelledby="resena-titulo-{{ $id }}">
        <p class="resena__estrellas" aria-hidden="true">★★★★★</p>
        <h2 class="resena__titulo" id="resena-titulo-{{ $id }}">{{ $titulo }}</h2>
        <p class="resena__texto">{{ $texto }}</p>
        <a class="boton boton--chico resena__boton" href="{{ $enlaceResena }}" target="_blank" rel="noopener">
            Dejar mi reseña en Google
        </a>
    </aside>
@endif
