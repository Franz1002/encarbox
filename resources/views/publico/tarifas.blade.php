@extends('publico.layout')

@section('titulo', 'Tarifas de almacenaje y entrega a domicilio | Encarbox')
@section('descripcion', 'Cuánto cuesta guardar una encomienda en Cochabamba: desde Bs ' . collect(config('encarbox.sitio.tarifas'))->min('bs') . ' cada ' . config('encarbox.periodo_dias') . ' días, según el tamaño. Entrega a domicilio desde Bs ' . \App\Services\CotizarDomicilio::desde() . '. Quien deja el paquete no paga.')

@section('contenido')
@php
    $s = config('encarbox.sitio');
    $dias = (int) config('encarbox.periodo_dias', 7);
    $domicilio = \App\Services\CotizarDomicilio::desde();
    $recojo = \App\Services\RecojoGratis::desde();
    // Si hay una promoción, hasta cuándo dura (App\Services\RecojoGratis)
    $recojoAclara = \App\Services\RecojoGratis::aclaracion();
    $menor = collect($s['tarifas'])->min('bs');
@endphp

<section class="cabeza">
    <div class="contenedor">
        <h1>Tarifas <span class="cabeza__sub">Almacenaje de encomiendas y entrega a domicilio en Cochabamba</span></h1>
        <p>Quien deja el paquete no paga nada. Paga quien lo recibe, y solo por lo que usa.</p>
    </div>
</section>

<section class="seccion">
    <div class="contenedor">
        <header class="seccion__titulo" data-aparece>
            <h2>Retiro en oficina</h2>
            <p>Se paga al retirar, según el tamaño, por cada {{ $dias }} días de custodia.</p>
        </header>

        @include('publico.parciales.tamanos')

        <p class="tarifas__ejemplo" data-aparece>
            Cada período de {{ $dias }} días que empieza se cobra completo: un paquete de Bs {{ $menor }} retirado
            el día {{ $dias }} paga Bs {{ $menor }}; retirado el día {{ $dias + 1 }}, paga Bs {{ $menor * 2 }}.
        </p>
    </div>
</section>

<section class="seccion seccion--azul">
    <div class="contenedor dos-precios">
        <article class="precio" data-aparece>
            @include('publico.parciales.icono', ['nombre' => 'camion'])
            <h2>Entrega a domicilio</h2>
            <p class="precio__monto"><small>desde</small> Bs {{ $domicilio }}</p>
            <p>Con el almacenaje incluido. El precio final depende de la distancia desde nuestra oficina y te lo decimos antes de que pagues.</p>
            <p><a class="boton boton--borde" href="#cotizar" data-cot-ir>Ver el precio hasta mi casa</a></p>
            <ul class="lista lista--clara">
                {{-- Desde el 28 de noviembre también se cobra en la puerta (CobroDomicilio::seCobraEnLaPuerta) --}}
                <li>Pagas con QR antes de la entrega.</li>
                <li>O al recibirlo, en efectivo o con QR, si lo coordinas con la oficina.</li>
            </ul>
        </article>

        <article class="precio precio--gratis" data-aparece>
            @include('publico.parciales.icono', ['nombre' => 'casa'])
            <h2>Recojo para vendedores</h2>
            <p class="precio__monto">Gratis</p>
            <p>Si tienes {{ $recojo }} pedidos o más, pasamos por tu casa o tu tienda a recogerlos sin costo.</p>
            <ul class="lista lista--clara">
                <li>Desde {{ $recojo }} paquetes por recojo.@if ($recojoAclara) {{ $recojoAclara }}@endif</li>
                <li>Con menos, los dejas en la oficina o lo coordinamos por WhatsApp.</li>
            </ul>
        </article>
    </div>
</section>

@include('publico.parciales.cotizador')

<section class="seccion seccion--papel">
    <div class="contenedor tarifas">
        <div data-aparece>
            <header class="seccion__titulo">
                <h2>En una mirada</h2>
                <p>Lo mismo, como en nuestro ticket.</p>
            </header>
        </div>

        {{-- La lista de precios va como un recibo: es el papel con el que el cliente ya nos conoce --}}
        <div class="tarifario" data-aparece>
            <dl>
                @foreach ($s['tarifas'] as $t)
                    <div>
                        <dt>{{ $t['nombre'] }} <small>{{ $t['detalle'] }}. Por cada {{ $dias }} días.</small></dt>
                        <dd class="tarifario__precio">Bs {{ $t['bs'] }}</dd>
                    </div>
                @endforeach
                <div>
                    <dt>Entrega a domicilio <small>Almacenaje incluido. Según la distancia.</small></dt>
                    <dd class="tarifario__precio">desde Bs {{ $domicilio }}</dd>
                </div>
                <div>
                    <dt>Recojo a vendedores <small>Desde {{ $recojo }} pedidos.</small></dt>
                    <dd class="tarifario__precio">Gratis</dd>
                </div>
            </dl>
        </div>
    </div>
</section>

@include('publico.parciales.llamado', [
    'frase' => '¿Tu pedido no entra en estos tamaños?',
    'texto' => 'Mándanos una foto o las medidas y te pasamos el precio.',
    'mensaje' => 'Hola, quisiera cotizar un paquete con Encarbox.',
    'boton' => 'Pedir cotización',
])
@endsection
