{{--
    «¿Cuánto cuesta llevarlo a mi casa?», en Tarifas (22 de diciembre, a pedido de Franz, 1A y 2A): marca su casa en el
    mapa y ve el total con los precios que haya en el panel en ese momento (App\Services\CotizarDomicilio::paraElSitio).

    El mapa pesa (unos 700 KB) y se mueve con el dedo en vez de la página: por eso se abre al tocar el botón, o solo si se
    llega con #cotizar desde el inicio. Es el propio y no el de Mapbox, que tiene un tope gratis por mes: una página que
    abre cualquiera no se lo puede gastar a los clientes. Guion en public/js/cotizar-sitio.js.
--}}
@php
    $s = config('encarbox.sitio');
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    // Armado aquí y no dentro de @json: esa instrucción parte lo que recibe por las comas
    $datosDelMapa = [
        'url' => route('tarifas.cotizar'),
        'token' => csrf_token(),
        'oficina' => config('encarbox.oficina'),
        'estilos' => [$v('vendor/leaflet/leaflet.css'), $v('css/mapa-encarbox.css')],
        'guiones' => [$v('vendor/leaflet/leaflet.js'), $v('js/mapa-encarbox.js')],
    ];
    $minimo = \App\Services\CobroDomicilio::bs(\App\Services\CotizarDomicilio::almacenajeMinimo());
@endphp

@push('cabeza')
    <link rel="stylesheet" href="{{ $v('css/ubicacion.css') }}">
    <link rel="stylesheet" href="{{ $v('css/cotizar-sitio.css') }}">
@endpush

@push('guiones')
    <script type="application/json" id="cot-datos">@json($datosDelMapa)</script>
    <script src="{{ $v('js/cotizar-sitio.js') }}" defer></script>
@endpush

<section class="seccion cot" id="cotizar">
    <div class="contenedor cot__caja">
        <header class="seccion__titulo">
            <h2>¿Cuánto cuesta llevarlo a mi casa?</h2>
            <p>Marca tu casa en el mapa y mira el precio al momento.</p>
        </header>

        <button type="button" class="boton boton--oscuro cot__abrir" data-cot-abrir>
            @include('publico.parciales.icono', ['nombre' => 'pin'])
            Abrir el mapa
        </button>

        <div class="cot__mapa" data-cot-cuerpo hidden>
            <div class="ubi-mapa">
                <div class="ubi-mapa__marco">
                    <div class="ubi-mapa__lienzo" data-cot-mapa role="application" aria-label="Mapa para marcar tu casa y ver el precio de la entrega"></div>
                    <button type="button" class="boton boton--borde ubi-gps" data-cot-gps>
                        @include('publico.parciales.icono', ['nombre' => 'pin'])
                        Usar mi ubicación
                    </button>
                </div>
            </div>

            <div class="ubi-precio cot__precio" data-cot-precio aria-live="polite" hidden>
                <p class="ubi-precio__rotulo" data-cot-rotulo>Te cuesta</p>
                <p class="ubi-precio__monto" data-cot-monto>…</p>
                <p class="ubi-precio__detalle" data-cot-promocion hidden></p>
                <p class="ubi-precio__detalle" data-cot-detalle></p>
            </div>
            <p class="ubi-mapa__ayuda" data-cot-ayuda aria-live="polite">Toca el mapa donde está tu casa.</p>

            <div class="cot__sigue" data-cot-sigue hidden>
                <p><strong>¿Ya te llegó el aviso de tu paquete?</strong> Toca «Quiero domicilio» en ese WhatsApp para pedirlo.</p>
                <p><strong>¿Vendes por internet?</strong> <a class="enlace" href="{{ route('vendedores') }}">Mira cómo entregamos tus pedidos</a></p>
            </div>
            <p class="cot__coordinar" data-cot-coordinar hidden>
                <a class="boton" href="https://wa.me/{{ $s['whatsapp'] }}?text={{ rawurlencode('Hola, quisiera saber cuánto cuesta una entrega a domicilio lejos del centro.') }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                    Consultar por WhatsApp
                </a>
            </p>
        </div>

        <p class="cot__nota">
            Incluye el almacenaje de un paquete pequeño ({{ $minimo }}). Puede variar por el tamaño del paquete o los días que
            esté guardado. El precio final te lo decimos antes de que pagues.
        </p>
    </div>
</section>
