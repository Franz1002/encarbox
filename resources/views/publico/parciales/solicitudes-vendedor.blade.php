{{--
    Lo que la vendedora le pide a la oficina sobre un paquete suyo (App\Services\SolicitudesPaquete, 22 de diciembre): que se
    corrija el celular o que se lo devuelvan. Formularios comunes: en la ventana los manda public/js/vendedor-paquete.js, y
    sin JavaScript vuelve la página del paquete con lo que pasó.
--}}
@use('App\Models\SolicitudPaquete')
@use('App\Services\EnlaceVendedor')
@use('App\Services\SolicitudesPaquete')
@use('App\Support\Telefono')
@php
    $ruta = route('vendedor.paquete.pedir', [$vendedor->enlace, $paquete->codigo]);
    $celularVa = SolicitudesPaquete::comoVa($paquete, SolicitudPaquete::CELULAR);
    $devolverVa = SolicitudesPaquete::comoVa($paquete, SolicitudPaquete::DEVOLVER);
    $textos = [
        'celular' => [
            'pendiente' => 'Nos pidió cambiar el celular a ' . Telefono::corto($celularVa?->celular) . '. La oficina lo está revisando.',
            'aceptada' => 'Corregimos el celular de su cliente.',
            'rechazada' => 'No cambiamos el celular.',
        ],
        'devolver' => [
            'pendiente' => 'Nos pidió que se lo devolvamos. La oficina le va a responder.',
            'aceptada' => 'Se lo guardamos: puede pasar a recogerlo a nuestra oficina.',
            'rechazada' => 'No podemos devolvérselo.',
        ],
    ];
@endphp

@if ($solicitudMensaje)
    <p class="ven-pide__mensaje" role="status">{{ $solicitudMensaje }}</p>
@endif
@if ($solicitudError)
    <p class="ven-pide__error" role="alert">{{ $solicitudError }}</p>
@endif

@foreach (['celular' => $celularVa, 'devolver' => $devolverVa] as $tipo => $va)
    @if ($va)
        <div class="ven-pide__va ven-pide__va--{{ $va->estado }}">
            <p><strong>{{ $textos[$tipo][$va->estado] }}</strong></p>
            @if ($va->respuesta)
                <p>«{{ $va->respuesta }}»</p>
            @endif
            @if ($va->estado === 'pendiente' || ($tipo === 'devolver' && $va->estado === 'aceptada'))
                <form method="post" action="{{ $ruta }}" data-solicitud>
                    @csrf
                    <input type="hidden" name="cancelar" value="{{ $tipo }}">
                    <button type="submit" class="ven-pide__cancelar">{{ $tipo === 'devolver' ? 'Ya no quiero que me lo devuelvan' : 'Cancelar lo que pedí' }}</button>
                </form>
            @endif
        </div>
    @endif
@endforeach

@if (SolicitudesPaquete::puedePedirCelular($paquete) && $celularVa?->estado !== 'pendiente')
    <details class="ven-pide" @if ($solicitudAbierta === 'celular') open @endif>
        <summary>El celular está mal</summary>
        <form method="post" action="{{ $ruta }}" data-solicitud>
            @csrf
            <input type="hidden" name="tipo" value="celular">
            <label for="pide-celular">¿Cuál es el celular correcto de su cliente?</label>
            <input id="pide-celular" name="celular" type="tel" inputmode="tel" maxlength="20" autocomplete="off" placeholder="8 dígitos" value="{{ $solicitudAbierta === 'celular' ? $solicitudCelular : '' }}" required>
            <p class="ven-detalle__nota ven-pide__nota">De otro país, con su código (+54…). La oficina lo revisa antes de cambiarlo.</p>
            <button type="submit" class="boton">Pedir que lo corrijan</button>
        </form>
    </details>
@endif

@if (SolicitudesPaquete::puedePedirDevolucion($paquete) && ! in_array($devolverVa?->estado, ['pendiente', 'aceptada'], true))
    <details class="ven-pide" @if ($solicitudAbierta === 'devolver') open @endif>
        <summary>Quiero que me lo devuelvan</summary>
        <form method="post" action="{{ $ruta }}" data-solicitud>
            @csrf
            <input type="hidden" name="tipo" value="devolver">
            <label for="pide-nota">¿Por qué? (opcional)</label>
            <input id="pide-nota" name="nota" type="text" maxlength="{{ SolicitudesPaquete::LARGO }}" autocomplete="off" placeholder="Mi cliente canceló el pedido">
            <p class="ven-detalle__nota ven-pide__nota">La oficina le responde aquí. Mientras tanto, si su cliente viene a recogerlo, se le puede entregar.</p>
            <button type="submit" class="boton">Pedir que me lo devuelvan</button>
        </form>
    </details>
@endif
