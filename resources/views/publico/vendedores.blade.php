@extends('publico.layout')

@section('titulo', 'Para vendedores | Encarbox')
@section('descripcion', 'Recojo sin costo, aviso por WhatsApp a cada cliente y entrega en oficina o a domicilio para quienes venden por internet en Cochabamba.')

@section('contenido')
@php
    $s = config('encarbox.sitio');
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    $desde = collect($s['tarifas'])->min('bs');
    $domicilio = (int) $s['domicilio_desde_bs'];
    $recojo = (int) $s['recojo_gratis_desde'];
@endphp

<section class="cabeza cabeza--video">
    <div class="contenedor mitades">
        <div>
            <h1>Tú vendes. Nosotros entregamos.</h1>
            <p>
                Si vendes por Facebook, TikTok, Instagram o WhatsApp, cada pedido te quita horas:
                coordinar, salir, esperar al cliente. Déjanos esa parte.
            </p>
            <div class="acciones">
                <a class="boton" href="https://wa.me/{{ $s['whatsapp'] }}?text={{ rawurlencode('Hola, vendo por internet y quisiera que recojan mis pedidos.') }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                    Pedir un recojo
                </a>
                <a class="boton boton--borde" href="{{ route('tarifas') }}">Ver tarifas</a>
            </div>
        </div>
        <figure class="foto foto--cabeza">
            <img src="{{ $v('img/sitio/recojo.webp') }}" width="500" height="610" fetchpriority="high"
                alt="Un repartidor de Encarbox, con polo azul y gorra, recibe una caja en la puerta de una casa.">
        </figure>
    </div>
</section>

<section class="seccion">
    <div class="contenedor">
        <header class="seccion__titulo" data-aparece>
            <h2>Así trabajamos contigo</h2>
            <p>De tu mesa de trabajo a las manos de tu cliente, en cuatro pasos.</p>
        </header>

        <ol class="pasos pasos--cuatro">
            <li data-aparece>
                <h3>Empacas tus pedidos</h3>
                <p>Cada uno con el nombre y el celular de tu cliente.</p>
            </li>
            <li data-aparece>
                <h3>Los recogemos o los traes</h3>
                <p>Con {{ $recojo }} pedidos o más pasamos a recogerlos sin costo. Con menos, los traes a la oficina o lo coordinamos.</p>
            </li>
            <li data-aparece>
                <h3>Avisamos a cada cliente</h3>
                <p>Le llega un WhatsApp con su ticket y elige: retirar en oficina o recibir en su casa.</p>
            </li>
            <li data-aparece>
                <h3>Entregamos</h3>
                <p>En oficina desde Bs {{ $desde }}; a domicilio desde Bs {{ $domicilio }}. Lo paga tu cliente.</p>
            </li>
        </ol>
    </div>
</section>

<section class="seccion seccion--azul">
    <div class="contenedor">
        <header class="seccion__titulo" data-aparece>
            <h2>Lo que ganas</h2>
        </header>
        <div class="trio trio--claro">
            <article class="trio__item" data-aparece>
                @include('publico.parciales.icono', ['nombre' => 'reloj'])
                <h3>Tiempo</h3>
                <p>Un solo recojo en vez de diez encuentros en la calle. Ese tiempo vuelve a tus ventas.</p>
            </article>
            <article class="trio__item" data-aparece>
                @include('publico.parciales.icono', ['nombre' => 'escudo'])
                <h3>Orden</h3>
                <p>Cada paquete con su número, su casillero y su comprobante. Sabes qué se entregó y qué sigue guardado.</p>
            </article>
            <article class="trio__item" data-aparece>
                @include('publico.parciales.icono', ['nombre' => 'mensaje'])
                <h3>Clientes atendidos</h3>
                <p>Tu cliente recibe su aviso al momento y decide cómo recibir. No tiene que perseguirte por WhatsApp.</p>
            </article>
        </div>
    </div>
</section>

<section class="seccion">
    <div class="contenedor preguntas">
        <header class="seccion__titulo" data-aparece>
            <h2>Lo que más nos preguntan los vendedores</h2>
        </header>
        <div class="preguntas__lista">
            <details open>
                <summary>¿Cuánto me cuesta a mí?</summary>
                <p>Nada por dejar tus paquetes. El almacenaje y el domicilio los paga tu cliente al recibir. El recojo es gratis desde {{ $recojo }} pedidos.</p>
            </details>
            <details>
                <summary>¿Y si tengo menos de {{ $recojo }} pedidos?</summary>
                <p>Los traes a la oficina, en {{ $s['direccion'] }}, o nos escribes y coordinamos el recojo. También puedes juntarlos hasta llegar a {{ $recojo }}.</p>
            </details>
            <details>
                <summary>¿Cómo sé que mi cliente recibió su paquete?</summary>
                <p>Te queda el comprobante con el número de cada paquete. Con ese número te decimos por WhatsApp si ya se entregó.</p>
            </details>
            <details>
                <summary>¿Qué pasa si mi cliente no retira su paquete?</summary>
                <p>Lo guardamos hasta {{ (int) ($s['plazo_custodia_dias'] ?? 30) }} días. Si se cumple el plazo, te avisamos para que decidas qué hacer.</p>
            </details>
        </div>
    </div>
</section>

@include('publico.parciales.llamado', [
    'frase' => '¿Tienes pedidos para hoy?',
    'texto' => 'Escríbenos cuántos son y dónde estás. Coordinamos el recojo.',
    'mensaje' => 'Hola, tengo pedidos para entregar y quisiera coordinar un recojo.',
    'boton' => 'Coordinar un recojo',
])
@endsection
