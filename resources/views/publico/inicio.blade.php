@extends('publico.layout')

@section('contenido')
@php
    $s = config('encarbox.sitio');
    $costo = (float) config('encarbox.costo_por_defecto', 3);
    $tarifa = $costo == (int) $costo ? (int) $costo : number_format($costo, 2);
    $dias = (int) config('encarbox.periodo_dias', 7);
    $wa = fn (string $texto) => 'https://wa.me/'.$s['whatsapp'].'?text='.rawurlencode($texto);
    $waPersonas = $wa('Hola, quisiera consultar sobre la custodia de un paquete.');
    $waNegocios = $wa('Hola, tengo un negocio y quisiera cotizar el almacenamiento y la entrega de mis pedidos.');
@endphp

{{-- Portada --}}
<section class="hero">
    <div class="contenedor">
        <img src="{{ asset('img/logo-encarbox.png') }}" alt="Encarbox">
        <h1>Logística y entrega de paquetes en Cochabamba</h1>
        <p class="eslogan">{{ $s['eslogan'] }}</p>
        <p>Guardamos encomiendas, almacenamos los productos de tu negocio y entregamos tus pedidos a domicilio o con retiro en oficina.</p>
        <div class="acciones">
            <a class="boton" href="#negocios">Tengo un negocio</a>
            <a class="boton borde" href="#como-funciona">Dejar o retirar un paquete</a>
        </div>
    </div>
</section>

{{-- Servicios --}}
<section class="seccion" id="servicios">
    <div class="contenedor">
        <h2>Nuestros servicios</h2>
        <p class="sub">Soluciones para personas, emprendedores y empresas (B2B y B2C).</p>
        <div class="pasos">
            <div class="tarjeta">
                <span class="etiqueta">Para personas</span>
                <h3>Custodia de encomiendas</h3>
                <p>Deja un paquete para otra persona. Lo guardamos con seguridad y el destinatario lo retira con su código.</p>
                <a class="enlace" href="#como-funciona">Ver cómo funciona →</a>
            </div>
            <div class="tarjeta destacada">
                <span class="etiqueta">Para negocios</span>
                <h3>Almacenamiento y entrega de pedidos</h3>
                <p>Recibimos y almacenamos tus productos, y los llevamos a tus clientes en Cochabamba.</p>
                <a class="enlace" href="#negocios">Ver ventajas →</a>
            </div>
        </div>
    </div>
</section>

{{-- Para negocios --}}
<section class="seccion suave" id="negocios">
    <div class="contenedor">
        <h2>Ventajas para tu negocio</h2>
        <p class="sub">{{ $s['eslogan'] }}</p>
        <div class="pasos">
            <div class="tarjeta">
                <span class="icono">→</span>
                <h3>Impulsa tus ventas</h3>
                <p>Concéntrate en vender. Nosotros llevamos tus pedidos a tus clientes.</p>
            </div>
            <div class="tarjeta">
                <span class="icono">→</span>
                <h3>Recibimos y almacenamos</h3>
                <p>Tus productos organizados y listos para cada pedido.</p>
            </div>
            <div class="tarjeta">
                <span class="icono">→</span>
                <h3>Entregamos tus pedidos</h3>
                <p>A domicilio o con retiro en nuestra oficina, como prefiera tu cliente.</p>
            </div>
        </div>
        <div class="cta">
            <div>
                <strong>Logística que impulsa tu empresa.</strong>
                <span>Cuéntanos qué vendes y cuántos pedidos manejas, y te pasamos una cotización.</span>
            </div>
            <a class="boton" href="{{ $waNegocios }}">Cotizar por WhatsApp</a>
        </div>
    </div>
</section>

{{-- Cómo funciona (personas) --}}
<section class="seccion" id="como-funciona">
    <div class="contenedor">
        <h2>Cómo funciona la custodia</h2>
        <p class="sub">Tres pasos, sin complicaciones.</p>
        <div class="pasos">
            <div class="tarjeta">
                <span class="numero">1</span>
                <h3>Dejas tu paquete</h3>
                <p>Lo traes a nuestra oficina y te damos un comprobante con el código de retiro.</p>
            </div>
            <div class="tarjeta">
                <span class="numero">2</span>
                <h3>Avisamos al destinatario</h3>
                <p>Le informamos que su paquete está listo para que lo recoja.</p>
            </div>
            <div class="tarjeta">
                <span class="numero">3</span>
                <h3>Lo retira con su código</h3>
                <p>El destinatario presenta su código y su número de celular y se lleva su paquete.</p>
            </div>
        </div>
    </div>
</section>

{{-- Tarifas --}}
<section class="seccion suave" id="tarifas">
    <div class="contenedor">
        <h2>Tarifas</h2>
        <p class="sub">En la custodia, quien deja el paquete no paga nada. El almacenaje lo paga el destinatario al retirar.</p>
        <div class="pasos">
            <div class="tarjeta">
                <div class="precio">Bs {{ $tarifa }}</div>
                <p>por cada {{ $dias }} días de almacenaje. La tarifa puede variar según el tamaño del paquete.</p>
            </div>
            <div class="tarjeta">
                <h3>Entrega a domicilio</h3>
                <p>El costo adicional depende de la zona de entrega.</p>
            </div>
            <div class="tarjeta">
                <h3>Negocios</h3>
                <p>Precio según el volumen de productos y pedidos. <a class="enlace" href="{{ $waNegocios }}">Pide tu cotización</a></p>
            </div>
        </div>
    </div>
</section>

{{-- Ubicación --}}
<section class="seccion" id="ubicacion">
    <div class="contenedor ubicacion">
        <div>
            <h2>Dónde estamos</h2>
            <p class="sub">{{ $s['direccion'] }}, Cochabamba</p>
            <p><strong>Horario de atención</strong><br>{{ $s['horario'] }}</p>
            <p style="margin-top:16px"><strong>WhatsApp</strong><br>
                @foreach ($s['telefonos'] as $tel)
                    <a class="enlace" href="https://wa.me/591{{ $tel }}">{{ $tel }}</a>@if (! $loop->last) · @endif
                @endforeach
            </p>
            <div class="acciones izq">
                <a class="boton" href="{{ $waPersonas }}">Escribir por WhatsApp</a>
                <a class="boton oscuro" href="{{ $s['mapa_url'] }}">Abrir en Google Maps</a>
            </div>
        </div>
        <iframe class="mapa" src="{{ $s['mapa_embed'] }}" loading="lazy" title="Mapa de Encarbox"></iframe>
    </div>
</section>
@endsection