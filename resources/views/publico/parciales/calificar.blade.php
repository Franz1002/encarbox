{{--
    «¿Cómo le fue?» (3 de diciembre, a pedido de Franz; App\Services\Calificaciones): en el seguimiento de un paquete
    entregado, de 1 a 5 estrellas y un comentario si quiere. Una sola vez. Después de calificar, con las estrellas que
    sean, se le ofrece la reseña en Google (parciales/resena-google.blade.php): Google no deja pedírsela solo a los
    contentos. Funciona sin JavaScript: las estrellas son botones de opción.
    $paquete y $calificacion (null si todavía no calificó).
--}}
<section class="seccion seg-resena" id="calificar">
    <div class="contenedor">
        @if ($calificacion)
            <aside class="resena" aria-labelledby="calificado-titulo">
                <p class="resena__estrellas" aria-label="{{ $calificacion->estrellas }} de 5 estrellas">{{ $calificacion->estrellasTexto() }}</p>
                <h2 class="resena__titulo" id="calificado-titulo">¡Gracias por contarnos!</h2>
                @if ($calificacion->estrellas >= \App\Services\Calificaciones::BUENA)
                    <p class="resena__texto">Nos alegra que le haya ido bien.</p>
                @else
                    <p class="resena__texto">Lo vamos a revisar para mejorar.</p>
                @endif
            </aside>

            {{-- A todos, con las estrellas que sean: pedírsela solo a los contentos va contra las reglas de Google --}}
            @include('publico.parciales.resena-google', [
                'id' => 'seguimiento',
                'titulo' => '¿Nos cuenta su experiencia en Google?',
                'texto' => 'Si quiere, deje también su opinión en Google. Toma un minuto y nos ayuda a mejorar.',
            ])
        @else
            <form class="resena calificar" method="post" action="{{ route('seguimiento.calificar', ['codigo' => $paquete->codigo]) }}#calificar">
                @csrf
                <h2 class="resena__titulo">¿Cómo le fue con su paquete?</h2>
                <fieldset class="calificar__estrellas">
                    <legend class="resena__texto">Toque las estrellas: 1 es mal, 5 es muy bien.</legend>
                    <div class="calificar__fila">
                        {{-- Al revés en el código y de izquierda a derecha en la pantalla: así una estrella pinta también las de su izquierda --}}
                        @foreach ([5, 4, 3, 2, 1] as $n)
                            <input class="calificar__radio" type="radio" name="estrellas" value="{{ $n }}" id="estrella-{{ $n }}" @checked((int) old('estrellas') === $n) required>
                            <label class="calificar__estrella" for="estrella-{{ $n }}">
                                <span aria-hidden="true">★</span>
                                <span class="calificar__oculto">{{ $n }} {{ $n === 1 ? 'estrella' : 'estrellas' }}</span>
                            </label>
                        @endforeach
                    </div>
                    @error('estrellas')<p class="seg-campo__error" role="alert">{{ $message }}</p>@enderror
                </fieldset>
                <div class="seg-campo calificar__comentario">
                    <label for="calificar-comentario">¿Algo que quiera contarnos? <span class="calificar__opcional">(si quiere)</span></label>
                    <textarea id="calificar-comentario" name="comentario" rows="3" maxlength="500">{{ old('comentario') }}</textarea>
                    @error('comentario')<p class="seg-campo__error" role="alert">{{ $message }}</p>@enderror
                </div>
                <button class="boton boton--chico" type="submit">Enviar</button>
            </form>
        @endif
    </div>
</section>
