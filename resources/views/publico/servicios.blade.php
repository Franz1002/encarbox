@extends('publico.layout')

@section('titulo', 'Encomiendas, almacenaje y entregas en Cochabamba | Encarbox')
@section('descripcion', 'Custodia de encomiendas con retiro en oficina, entrega de paquetes a domicilio y almacén de productos para tiendas en línea en Cochabamba.')

@section('contenido')
@php
    $s = config('encarbox.sitio');
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    $dias = (int) config('encarbox.periodo_dias', 7);
    $desde = collect($s['tarifas'])->min('bs');
    $domicilio = \App\Services\CotizarDomicilio::desde();
    $recojo = \App\Services\RecojoGratis::desde();
    // Si hay una promoción, hasta cuándo dura (App\Services\RecojoGratis)
    $recojoAclara = \App\Services\RecojoGratis::aclaracion();
    $plazo = (int) ($s['plazo_custodia_dias'] ?? 30);
@endphp

<section class="cabeza">
    <div class="contenedor">
        <h1>Servicios <span class="cabeza__sub">Encomiendas, almacenaje y entregas a domicilio en Cochabamba</span></h1>
        <p>Guardamos, avisamos y entregamos. Elige lo que necesitas; se combinan entre sí.</p>
    </div>
</section>

<section class="seccion">
    <div class="contenedor detalle">
        <article class="detalle__fila" id="custodia" data-aparece>
            <div class="detalle__marca">@include('publico.parciales.icono', ['nombre' => 'tienda'])</div>
            <div>
                <h2>Custodia y retiro en oficina</h2>
                <p>
                    Dejas un paquete para otra persona y lo guardamos hasta {{ $plazo }} días. Al registrarlo
                    imprimimos su ticket y le avisamos al destinatario por WhatsApp.
                </p>
                <ul class="lista">
                    <li>Quien deja el paquete no paga nada.</li>
                    <li>El destinatario lo retira con su número de paquete y su celular.</li>
                    <li>Paga desde Bs {{ $desde }} por cada {{ $dias }} días, según el tamaño.</li>
                    <li>Si lo recoge otra persona, presenta los mismos datos y su carnet.</li>
                </ul>
            </div>
        </article>

        <article class="detalle__fila" id="domicilio" data-aparece>
            <div class="detalle__marca">@include('publico.parciales.icono', ['nombre' => 'camion'])</div>
            <div>
                <h2>Entrega a domicilio</h2>
                <p>
                    El destinatario toca "Quiero domicilio" en su aviso de WhatsApp y manda su ubicación.
                    Le decimos cuánto cuesta, paga con QR y se lo llevamos.
                </p>
                <ul class="lista">
                    <li>Desde Bs {{ $domicilio }}, con el almacenaje incluido. El precio depende de la distancia.</li>
                    <li>Se paga con QR antes de la entrega, o al recibirlo si lo coordinas con la oficina.</li>
                    <li>Entregamos en Cochabamba, de lunes a sábado.</li>
                    <li>Queda anotado quién recibió y dónde se entregó.</li>
                </ul>
            </div>
        </article>

        <article class="detalle__fila" id="recojo" data-aparece>
            <div class="detalle__marca">@include('publico.parciales.icono', ['nombre' => 'casa'])</div>
            <div>
                <h2>Recojo sin costo para vendedores</h2>
                <p>
                    Si tienes {{ $recojo }} pedidos o más, vamos a tu casa o a tu tienda y los recogemos gratis.
                    Los registramos ahí mismo, desde el celular.
                </p>
                <ul class="lista">
                    <li>Sin costo desde {{ $recojo }} paquetes por recojo.@if ($recojoAclara) {{ $recojoAclara }}@endif</li>
                    <li>Si tienes menos, escríbenos y lo coordinamos.</li>
                    <li>Recibes por WhatsApp un comprobante con todos tus paquetes.</li>
                    <li>Cada cliente recibe su aviso apenas se registra su paquete.</li>
                </ul>
                <p><a class="enlace" href="{{ route('vendedores') }}">Ver cómo trabajamos con vendedores</a></p>
            </div>
        </article>

        <article class="detalle__fila" id="avisos" data-aparece>
            <div class="detalle__marca">@include('publico.parciales.icono', ['nombre' => 'mensaje'])</div>
            <div>
                <h2>Avisos por WhatsApp</h2>
                <p>
                    Nadie tiene que llamar para preguntar. El destinatario recibe un mensaje con su ticket
                    y elige ahí mismo cómo quiere recibir su paquete.
                </p>
                <ul class="lista">
                    <li>Aviso con el ticket en PDF y botones para elegir.</li>
                    <li>Confirmación del pago y del día de entrega.</li>
                    <li>Desde nuestro número oficial de avisos.</li>
                </ul>
            </div>
        </article>
    </div>
</section>

<section class="seccion seccion--papel">
    <div class="contenedor mitades">
        <figure class="foto foto--polo" data-aparece>
            <img src="{{ $v('img/sitio/polo.webp') }}" width="608" height="800" loading="lazy"
                alt="El polo azul oscuro del personal de Encarbox, con el logo verde en el pecho.">
        </figure>
        <div data-aparece>
            <header class="seccion__titulo">
                <h2>Nos reconoces por el polo azul</h2>
                <p>Quien recoge o entrega un paquete de Encarbox va identificado con el polo y el logo de la empresa.</p>
            </header>
            <ul class="lista">
                <li>El repartidor te muestra el paquete con su talón y su número.</li>
                {{-- El total en la puerta puede sumar almacenaje si pasaron más días: por eso no se promete que sea igual --}}
                <li>Si ya pagaste con QR, no te cobra nada. Solo cobra en la puerta si lo coordinaste antes con la oficina.</li>
                <li>Antes de pagarle, compara con el monto que te mandamos por WhatsApp. Si es distinto, escríbenos.</li>
                <li>Si tienes otra duda, escríbenos antes de entregar o recibir algo.</li>
            </ul>
        </div>
    </div>
</section>

@include('publico.parciales.llamado', [
    'frase' => '¿No sabes qué servicio te conviene?',
    'texto' => 'Cuéntanos qué necesitas mandar o recibir y te lo decimos.',
    'mensaje' => 'Hola, quisiera saber qué servicio de Encarbox me conviene.',
])
@endsection
