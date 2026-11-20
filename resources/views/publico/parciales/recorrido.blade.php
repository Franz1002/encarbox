{{--
    El recorrido de un paquete, animado: el registro con su ticket, el aviso de WhatsApp al
    destinatario, el pedido a domicilio con su ubicación, el pago por QR y la entrega.
    Es la misma secuencia que hace el sistema de verdad, con datos inventados.

    Lo mueve public/js/sitio-paginas.js: va marcando cada pieza con la clase "visto" cuando llega
    su paso (data-desde). Sin JavaScript, o con "reducir movimiento", se ve todo a la vez.
    $pasos (opcional): la lista de pasos al costado, para "Cómo funciona".
--}}
@php
    $pasos = $pasos ?? null;
    $domicilio = (int) config('encarbox.sitio.domicilio_desde_bs', 18);
@endphp
<div class="recorrido {{ $pasos ? 'recorrido--con-pasos' : '' }}" data-recorrido>
    @if ($pasos)
        <ol class="recorrido__pasos">
            @foreach ($pasos as $i => $paso)
                <li>
                    <button type="button" data-recorrido-paso="{{ $i + 1 }}">
                        <strong>{{ $paso[0] }}</strong>
                        <span>{{ $paso[1] }}</span>
                    </button>
                </li>
            @endforeach
        </ol>
    @endif

    {{-- Para los lectores de pantalla el dibujo se resume en una frase: lo de adentro es decoración --}}
    <div class="recorrido__escena" role="img"
        aria-label="Animación: se registra un paquete y sale su ticket, al destinatario le llega un WhatsApp, pide que se lo lleven a su casa, paga con QR y lo recibe.">
        <div class="recorrido__telefono" aria-hidden="true">
            <div class="recorrido__barra">
                <img src="{{ asset('img/sitio/isotipo.webp') }}" alt="" width="28" height="28">
                <span>Encarbox<small>Avisos de paquetes</small></span>
            </div>
            <div class="recorrido__chat" data-recorrido-chat>
                <p class="globo globo--suyo" data-desde="2">
                    Hola Daniela. Tiene un paquete de <b>Tienda El Sol</b> en Encarbox.
                    <span class="globo__adjunto">@include('publico.parciales.icono', ['nombre' => 'caja']) Ticket ENB-7K2M4Q.pdf</span>
                    <span class="globo__botones"><i>Retiro en oficina</i><i class="globo__elegido">Quiero domicilio</i></span>
                </p>
                <p class="globo globo--mio" data-desde="3">Quiero domicilio</p>
                <p class="globo globo--mio globo--ubicacion" data-desde="3">
                    @include('publico.parciales.icono', ['nombre' => 'pin']) Mi ubicación
                </p>
                <p class="globo globo--suyo" data-desde="4">
                    La entrega a domicilio de su paquete cuesta <b>Bs {{ $domicilio }}</b>. Pague con este QR.
                    <span class="globo__qr">@include('publico.parciales.icono', ['nombre' => 'qr'])</span>
                </p>
                <p class="globo globo--suyo globo--bien" data-desde="5">
                    @include('publico.parciales.icono', ['nombre' => 'visto']) Pago confirmado. Se lo llevamos mañana.
                </p>
            </div>
        </div>

        {{-- El ticket que sale al registrar --}}
        <div class="recorrido__ticket" data-desde="1" aria-hidden="true">
            <b>ENCARBOX</b>
            <span>Recibo R-00128</span>
            <span>Para: Daniela C.</span>
            <strong>ENB-7K2M4Q</strong>
        </div>

        {{-- El mapa: de la oficina a la casa del destinatario --}}
        <div class="recorrido__mapa" data-desde="3" aria-hidden="true">
            <svg viewBox="0 0 220 150" focusable="false">
                <g class="recorrido__calles">
                    <path d="M0 30h220M0 75h220M0 120h220M35 0v150M90 0v150M150 0v150M195 0v150"/>
                </g>
                <path class="recorrido__ruta" pathLength="1" d="M35 120V75h55V30h105"/>
                <g class="recorrido__punto"><circle cx="35" cy="120" r="7"/><text x="48" y="137">Oficina</text></g>
                <g class="recorrido__punto recorrido__punto--casa" data-desde="6"><circle cx="195" cy="30" r="7"/><text x="150" y="18">Entregado</text></g>
            </svg>
        </div>
    </div>
</div>
