{{--
    El detalle de un paquete para su vendedora (App\Services\PaqueteDelVendedor, 22 de diciembre): su camino con fechas y
    lo que puede hacer. Va en la ventana de «Mis paquetes» (public/js/vendedor-paquete.js) y en su propia página, sin
    JavaScript (publico/vendedor-paquete.blade.php). $recordarle lleva el celular de su cliente: solo está mientras el
    paquete lo espera en la oficina.
--}}
@use('App\Services\EnlaceVendedor')
@php [$estado, , $tono] = EnlaceVendedor::estado($paquete); @endphp
<div class="ven-detalle">
    <p class="ven-detalle__codigo">{{ $paquete->codigo }}</p>
    <h2 class="ven-detalle__nombre" id="ven-detalle-nombre" tabindex="-1">{{ $paquete->destinatario_nombre }}</h2>
    @if (filled($paquete->descripcion))
        <p class="ven-detalle__que">{{ $paquete->descripcion }}</p>
    @endif
    <p><span class="ven-estado ven-estado--{{ $tono }}">{{ $estado }}</span></p>

    <ol class="ven-pasos">
        @foreach ($pasos as $paso)
            <li class="ven-paso ven-paso--{{ $paso['estado'] }}" @if (in_array($paso['estado'], ['ahora', 'aviso'], true)) aria-current="step" @endif>
                <span class="ven-paso__titulo">{{ $paso['titulo'] }}</span>
                @if (filled($paso['detalle']))
                    <span class="ven-paso__detalle">{{ $paso['detalle'] }}</span>
                @endif
            </li>
        @endforeach
    </ol>

    <div class="ven-detalle__acciones">
        @if ($recordarle)
            <a class="boton" href="{{ $recordarle }}" target="_blank" rel="noopener noreferrer">
                @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                {{ $faltaAvisarle ? 'Avisarle a mi cliente' : 'Recordarle a mi cliente' }}
            </a>
            <p class="ven-detalle__nota">Se abre su WhatsApp, en el chat de su cliente, con el mensaje ya escrito.</p>
        @endif
        @if ($compartir)
            {{-- Con el menú de compartir del celular, si lo tiene (js); si no, WhatsApp, y ella elige a quién --}}
            <a class="ven-detalle__boton" href="https://wa.me/?text={{ rawurlencode($compartir) }}" target="_blank" rel="noopener noreferrer" data-compartir="{{ $compartir }}">Compartir seguimiento</a>
        @endif
        <a class="ven-detalle__boton" href="{{ $consultarnos }}" target="_blank" rel="noopener noreferrer">Consultar por este paquete</a>
        @include('publico.parciales.solicitudes-vendedor')
    </div>
</div>
