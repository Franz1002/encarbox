@extends('publico.layout')

@section('titulo', 'Cómo dejar y recoger una encomienda | Encarbox Cochabamba')
@section('descripcion', 'Así funciona Encarbox: deje su encomienda en la oficina, avisamos por WhatsApp y el destinatario la recoge o la recibe a domicilio en Cochabamba.')

@section('contenido')
@php
    $s = config('encarbox.sitio');
    $dias = (int) config('encarbox.periodo_dias', 7);
    $desde = collect($s['tarifas'])->min('bs');
    $domicilio = \App\Services\CotizarDomicilio::desde();
    $plazo = (int) ($s['plazo_custodia_dias'] ?? 30);
    $abandono = (int) ($s['plazo_abandono_dias'] ?? 15);
    $tope = (int) ($s['tope_sin_valor_bs'] ?? 100);
@endphp

<section class="cabeza">
    <div class="contenedor">
        <h1>Cómo funciona <span class="cabeza__sub">Dejar, guardar y recoger una encomienda en Cochabamba</span></h1>
        <p>Sigue un paquete desde que llega a la oficina hasta que lo recibe su dueño.</p>
    </div>
</section>

{{-- El recorrido completo, paso a paso. Se puede tocar cada paso --}}
<section class="seccion seccion--azul seccion--recorrido">
    <div class="contenedor">
        @include('publico.parciales.recorrido', ['pasos' => [
            ['Se registra el paquete', 'Sale su ticket con el número de paquete y un talón para pegarlo en la caja.'],
            ['Llega el aviso', 'El destinatario recibe un WhatsApp con su ticket y dos botones para elegir.'],
            ['Pide domicilio', 'Toca "Quiero domicilio" y manda su ubicación. La ruta se mide por las calles.'],
            ['Paga con QR', 'Le decimos el total y paga desde su banco. Nos manda su comprobante.'],
            ['Confirmamos', 'Revisamos el pago y le avisamos qué día se lo llevamos.'],
            ['Lo recibe', 'El repartidor lo entrega en su puerta. Queda anotado dónde y a quién.'],
        ]])
    </div>
</section>

<section class="seccion">
    <div class="contenedor">
        <header class="seccion__titulo" data-aparece>
            <h2>Si prefieres retirarlo en la oficina</h2>
            <p>Es lo más simple y lo más barato.</p>
        </header>
        <ol class="pasos">
            <li data-aparece>
                <h3>Recibes el aviso</h3>
                <p>Te llega un WhatsApp con tu ticket. Toca "Retiro en oficina" y te mandamos la dirección y el mapa.</p>
            </li>
            <li data-aparece>
                <h3>Vienes cuando puedas</h3>
                <p>{{ $s['horario'] }}. Guardamos tu paquete hasta {{ $plazo }} días.</p>
            </li>
            <li data-aparece>
                <h3>Lo retiras con tus datos</h3>
                <p>Tu número de paquete y tu celular. Pagas desde Bs {{ $desde }} por cada {{ $dias }} días de custodia.</p>
            </li>
        </ol>
        <p class="seccion__sigue" data-aparece><a class="enlace" href="{{ route('como-llegar') }}">Ver cómo llegar a la oficina</a></p>
    </div>
</section>

{{-- Preguntas frecuentes: las respuestas resumen los términos del servicio --}}
<section class="seccion seccion--papel" id="preguntas">
    <div class="contenedor preguntas">
        <header class="seccion__titulo" data-aparece>
            <h2>Preguntas frecuentes</h2>
            <p>
                Lo esencial, en corto. El detalle está en los
                <a class="enlace" href="{{ route('terminos') }}">términos del servicio</a>.
            </p>
        </header>

        <div class="preguntas__lista">
            <details open>
                <summary>¿Qué necesito para retirar un paquete?</summary>
                <p>
                    El número de paquete y el celular del destinatario. Si lo recoge otra persona, presenta
                    esos mismos datos y además su carnet de identidad.
                </p>
            </details>
            <details>
                <summary>¿Cuánto cuesta y quién paga?</summary>
                <p>
                    Quien deja el paquete no paga nada. El destinatario paga desde Bs {{ $desde }} por cada período
                    de {{ $dias }} días al retirar, según el tamaño. A domicilio, desde Bs {{ $domicilio }}.
                </p>
            </details>
            <details>
                <summary>¿Cuánto tiempo guardan un paquete?</summary>
                <p>
                    Hasta {{ $plazo }} días. Si se cumple el plazo y no logramos entregarlo, avisamos al remitente.
                    Si en los {{ $abandono }} días siguientes nadie lo retira, el paquete se considera abandonado.
                </p>
            </details>
            <details>
                <summary>¿Cómo pago el domicilio?</summary>
                <p>
                    Con el QR que te mandamos por WhatsApp, antes de la entrega: nos envías la foto de tu comprobante
                    y te confirmamos el día. Si prefieres pagar al recibirlo, en efectivo o con QR, coordínalo antes
                    con la oficina.
                </p>
            </details>
            <details>
                <summary>¿Qué pasa si no estoy cuando llega el repartidor?</summary>
                <p>
                    El paquete vuelve a la oficina. Puedes retirarlo ahí o pedir un nuevo domicilio, que se paga de nuevo.
                </p>
            </details>
            <details>
                <summary>¿Qué no reciben?</summary>
                <p>
                    Armas, municiones, explosivos o material inflamable; drogas o sustancias ilegales o peligrosas;
                    animales vivos y alimentos perecibles; y cualquier objeto prohibido por la ley. Dinero, joyas
                    y documentos, solo en sobre o caja cerrada y con su valor declarado.
                </p>
            </details>
            <details>
                <summary>¿Qué pasa si un paquete se pierde o se daña?</summary>
                <p>
                    Si ocurre bajo nuestro cuidado y por nuestra responsabilidad, respondemos hasta el valor
                    declarado al registrarlo. Si no se declaró un valor, hasta Bs {{ $tope }}.
                </p>
            </details>
        </div>
    </div>
</section>

@include('publico.parciales.llamado', [
    'frase' => '¿Esperas un paquete y no te llegó el aviso?',
    'texto' => 'Escríbenos con tu nombre y tu celular y lo buscamos.',
    'mensaje' => 'Hola, estoy esperando un paquete en Encarbox y quisiera consultar.',
])
@endsection
