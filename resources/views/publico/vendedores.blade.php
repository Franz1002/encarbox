@extends('publico.layout')

@section('titulo', 'Entregas y almacén para tiendas en línea | Encarbox')
@section('descripcion', '¿Vendes por Facebook, Instagram o TikTok en Cochabamba? Guardamos tus productos, avisamos a cada cliente por WhatsApp y entregamos en oficina o a domicilio.')

@push('cabeza')
    <link rel="stylesheet" href="{{ asset('css/solicitud-vendedor.css') . '?v=' . filemtime(public_path('css/solicitud-vendedor.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/celular-pais.css') . '?v=' . filemtime(public_path('css/celular-pais.css')) }}">
@endpush

@push('guiones')
    <script src="{{ asset('js/celular-pais.js') . '?v=' . filemtime(public_path('js/celular-pais.js')) }}" defer></script>
@endpush

@section('contenido')
@php
    $s = config('encarbox.sitio');
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    $desde = collect($s['tarifas'])->min('bs');
    $domicilio = \App\Services\CotizarDomicilio::desde();
    $recojo = \App\Services\RecojoGratis::desde();
    // Si hay una promoción, hasta cuándo dura (App\Services\RecojoGratis)
    $recojoAclara = \App\Services\RecojoGratis::aclaracion();
@endphp

<section class="cabeza cabeza--video">
    <div class="contenedor mitades mitades--video">
        <div>
            <h1>Tú vendes. Nosotros entregamos. <span class="cabeza__sub">Entregas y almacén para tiendas en línea en Cochabamba</span></h1>
            <p>
                Si vendes por Facebook, TikTok, Instagram o WhatsApp, cada pedido te quita horas:
                coordinar, salir, esperar al cliente. Déjanos esa parte.
            </p>
            {{-- Primero el formulario, que llega al panel; el recojo, después (22 de diciembre, 2A) --}}
            <div class="acciones">
                <a class="boton" href="#quiero-ser-vendedor">Quiero ser vendedor</a>
                <a class="boton boton--borde" href="https://wa.me/{{ $s['whatsapp'] }}?text={{ rawurlencode('Hola, vendo por internet y quisiera que recojan mis pedidos.') }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                    Pedir un recojo
                </a>
            </div>
        </div>
        {{-- Desde el 28 de noviembre, el video de cómo viaja un paquete en lugar de la foto: lo que más les interesa a
             los vendedores, en 45 segundos --}}
        @include('publico.parciales.video', [
            'archivo' => 'operacion',
            'portada' => 'video-operacion.webp',
            'titulo' => 'Video: así viaja tu paquete con Encarbox, de la oficina a la puerta de tu cliente',
            'pie' => 'Así viaja un paquete, de tu tienda a la puerta de tu cliente.',
        ])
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
                <p>Con {{ $recojo }} pedidos o más pasamos a recogerlos sin costo. Con menos, los traes a la oficina o lo coordinamos.@if ($recojoAclara) <strong>{{ $recojoAclara }}</strong>@endif</p>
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

{{-- La app de los vendedores (22 de diciembre, a pedido de Franz, 1A): capturas de la página de verdad, con una tienda y
     clientes inventados y los celulares tapados. Si la app cambia mucho, se sacan otra vez (mira "Mejoras del sitio") --}}
<section class="seccion seccion--papel" id="tu-app">
    <div class="contenedor">
        <header class="seccion__titulo" data-aparece>
            <h2>Tus paquetes, en tu celular</h2>
            <p>Te damos una página privada, sin contraseña. La abres con tu enlace y la puedes instalar como una app.</p>
        </header>

        <div class="app-vistas" tabindex="0" role="group" aria-label="Capturas de la página de un vendedor">
            @foreach ([
                ['app-paquetes', 'Sabes dónde está cada uno', 'En la oficina, en camino o entregado. Y encuentras cualquiera por nombre, celular o qué es.', 'La lista de paquetes de una tienda: cuántos están en la oficina, cuántos van a domicilio y cuántos se entregaron.'],
                ['app-recordar', 'Le recuerdas a tu cliente', 'Si tarda en recogerlo, tocas un botón y se abre WhatsApp con el mensaje ya escrito.', 'El detalle de un paquete: cuándo se recibió, cuándo se avisó al cliente y el botón «Recordarle a mi cliente».'],
                ['app-clientes', 'Eliges a tus clientes', 'A quien ya le enviaste no lo escribes otra vez: su nombre y su celular se llenan solos.', 'La lista «Mis clientes» en orden alfabético, con un buscador.'],
                ['app-recojo', 'Pides tu recojo', "Eliges el día y pasamos por tu casa o tu tienda. Sin costo desde {$recojo} pedidos.", 'El pedido de recojo, con los días para elegir.'],
            ] as [$archivo, $titulo, $texto, $alt])
                <figure class="app-vista">
                    <img src="{{ $v("img/sitio/{$archivo}.webp") }}" width="600" height="1200" loading="lazy" alt="{{ $alt }}">
                    <figcaption>
                        <h3>{{ $titulo }}</h3>
                        <p>{{ $texto }}</p>
                    </figcaption>
                </figure>
            @endforeach
        </div>

        <div class="app-vistas__sigue">
            <a class="boton" href="#quiero-ser-vendedor">Quiero ser vendedor</a>
            <p>Tienda y clientes de ejemplo.</p>
        </div>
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


@include('publico.parciales.proxima-sucursal')

{{-- «Quiero ser vendedor» (App\Services\SolicitudesVendedor, 27 de noviembre): queda como solicitud; el personal le
     escribe para verificarlo y, al aprobarla, le envía su enlace privado --}}
@php
    $enviada = session('solicitud_enviada');
    $errores = $errors->getBag('solicitud');
    $campo = fn (string $nombre) => $errores->has($nombre) ? 'sol-campo sol-campo--error' : 'sol-campo';
@endphp
<section class="seccion sol" id="quiero-ser-vendedor">
    <div class="contenedor sol__fila">
        <div class="sol__texto" data-aparece>
            <h2>Quiero ser vendedor</h2>
            <p>Déjanos tus datos y te escribimos por WhatsApp para conocerte. Cuando confirmemos tu cuenta, te enviamos tu enlace privado:</p>
            <ul class="sol__lista">
                <li>Anotas los pedidos que nos vas a dejar: uno por uno, pegando tu lista o subiendo un Excel.</li>
                <li>Ves cómo va cada paquete: en la oficina, en camino o entregado.</li>
                <li>Tu resumen de cada mes, sin pedirlo.</li>
            </ul>
            <p class="sol__nota">No pedimos fotos de tu carnet: te lo pedimos en persona la primera vez que traigas tus paquetes.</p>
        </div>

        @if ($enviada)
            <div class="sol-form sol-listo" role="status" tabindex="-1" data-aparece>
                @include('publico.parciales.icono', ['nombre' => 'mensaje'])
                <h3>¡Gracias{{ $enviada['nombre'] ? ', ' . $enviada['nombre'] : '' }}!</h3>
                <p>Recibimos tu solicitud. Te escribiremos{{ $enviada['telefono'] ? ' al ' . $enviada['telefono'] : '' }} por WhatsApp para confirmar tus datos, en nuestro horario de atención.</p>
                <p>Si te urge, escríbenos tú: <a class="enlace" href="https://wa.me/{{ $s['whatsapp'] }}?text={{ rawurlencode('Hola, acabo de enviar mi solicitud para ser vendedor.') }}" target="_blank" rel="noopener">WhatsApp</a>.</p>
            </div>
        @else
            <form class="sol-form" method="post" action="{{ route('vendedores.solicitud') }}" novalidate data-aparece>
                @csrf

                @if ($errores->has('general'))
                    <p class="sol-form__error" role="alert">{{ $errores->first('general') }}</p>
                @endif

                <div class="sol-form__par">
                    <div class="{{ $campo('nombre') }}">
                        <label for="sol-nombre">Tu nombre</label>
                        <input id="sol-nombre" name="nombre" type="text" value="{{ old('nombre') }}" maxlength="120" autocomplete="name" required
                               @if ($errores->has('nombre')) aria-invalid="true" aria-describedby="sol-nombre-error" @endif>
                        @if ($errores->has('nombre'))<p class="sol-campo__error" id="sol-nombre-error">{{ $errores->first('nombre') }}</p>@endif
                    </div>
                    <div class="{{ $campo('tienda') }}">
                        <label for="sol-tienda">Tu tienda o página</label>
                        <input id="sol-tienda" name="tienda" type="text" value="{{ old('tienda') }}" maxlength="120" autocomplete="organization" required
                               @if ($errores->has('tienda')) aria-invalid="true" aria-describedby="sol-tienda-error" @endif>
                        @if ($errores->has('tienda'))<p class="sol-campo__error" id="sol-tienda-error">{{ $errores->first('tienda') }}</p>@endif
                    </div>
                </div>

                <div class="sol-form__par">
                    <div class="{{ $campo('telefono') }}">
                        <label for="sol-telefono">Tu celular de WhatsApp</label>
                        {{-- Con el país a la izquierda (public/js/celular-pais.js): Bolivia si va sin código --}}
                        <span class="eb-celular" data-celular-grupo>
                            {!! \App\Support\Telefono::botonPais(old('telefono')) !!}
                            <input id="sol-telefono" name="telefono" type="tel" inputmode="tel" value="{{ old('telefono') }}" maxlength="30" placeholder="8 dígitos" autocomplete="tel" required data-celular
                                   @if ($errores->has('telefono')) aria-invalid="true" aria-describedby="sol-telefono-error" @endif>
                        </span>
                        @if ($errores->has('telefono'))<p class="sol-campo__error" id="sol-telefono-error">{{ $errores->first('telefono') }}</p>@endif
                    </div>
                    <div class="{{ $campo('que_vende') }}">
                        <label for="sol-que">¿Qué vendes?</label>
                        <input id="sol-que" name="que_vende" type="text" value="{{ old('que_vende') }}" maxlength="200" placeholder="Ropa, cosméticos, accesorios…" required
                               @if ($errores->has('que_vende')) aria-invalid="true" aria-describedby="sol-que-error" @endif>
                        @if ($errores->has('que_vende'))<p class="sol-campo__error" id="sol-que-error">{{ $errores->first('que_vende') }}</p>@endif
                    </div>
                </div>

                <div class="{{ $campo('red_social') }}">
                    <label for="sol-red">Enlace de tu página <span>(opcional)</span></label>
                    <input id="sol-red" name="red_social" type="url" inputmode="url" value="{{ old('red_social') }}" maxlength="255" placeholder="facebook.com/tutienda" autocomplete="url"
                           aria-describedby="sol-red-ayuda{{ $errores->has('red_social') ? ' sol-red-error' : '' }}"
                           @if ($errores->has('red_social')) aria-invalid="true" @endif>
                    <p class="sol-campo__ayuda" id="sol-red-ayuda">De Facebook, Instagram o TikTok. Nos ayuda a conocerte antes de llamarte.</p>
                    @if ($errores->has('red_social'))<p class="sol-campo__error" id="sol-red-error">{{ $errores->first('red_social') }}</p>@endif
                </div>

                <div class="{{ $campo('zona') }}">
                    <label for="sol-zona">Tu zona <span>(opcional)</span></label>
                    <input id="sol-zona" name="zona" type="text" value="{{ old('zona') }}" maxlength="120" placeholder="Barrio desde donde envías">
                </div>

                {{-- Para robots: una persona no lo ve ni lo llena --}}
                <div class="sol-form__trampa" aria-hidden="true">
                    <label for="sol-sitio">No llenes este campo</label>
                    <input id="sol-sitio" name="sitio_web" type="text" tabindex="-1" autocomplete="off">
                </div>

                <div class="{{ $campo('acepto') }} sol-campo--casilla">
                    <label>
                        <input name="acepto" type="checkbox" value="1" @checked(old('acepto')) required
                               @if ($errores->has('acepto')) aria-invalid="true" aria-describedby="sol-acepto-error" @endif>
                        <span>Acepto los <a class="enlace" href="{{ route('terminos') }}" target="_blank">términos</a> y la <a class="enlace" href="{{ route('privacidad') }}" target="_blank">política de privacidad</a>.</span>
                    </label>
                    @if ($errores->has('acepto'))<p class="sol-campo__error" id="sol-acepto-error">{{ $errores->first('acepto') }}</p>@endif
                </div>

                <button class="boton sol-form__boton" type="submit">Enviar mi solicitud</button>
            </form>
        @endif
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
                <p>Nada por dejar tus paquetes. El almacenaje y el domicilio los paga tu cliente al recibir. El recojo es gratis desde {{ $recojo }} pedidos.@if ($recojoAclara) {{ $recojoAclara }}@endif</p>
            </details>
            <details>
                <summary>¿Y si tengo menos de {{ $recojo }} pedidos?</summary>
                <p>Los traes a la oficina, en {{ $s['direccion'] }}, o nos escribes y coordinamos el recojo. También puedes juntarlos hasta llegar a {{ $recojo }}.</p>
            </details>
            <details>
                <summary>¿Cómo sé que mi cliente recibió su paquete?</summary>
                <p>Lo ves en tu página: cada paquete dice si está en la oficina, en camino o entregado, y qué día. También puedes activar los avisos en tu celular.</p>
            </details>
            <details>
                <summary>¿Qué pasa si mi cliente no retira su paquete?</summary>
                <p>Lo guardamos hasta {{ (int) ($s['plazo_custodia_dias'] ?? 30) }} días. Si se cumple el plazo, te avisamos para que decidas qué hacer.</p>
            </details>
            {{-- «Pedir mi enlace» (21 de diciembre): el WhatsApp del sistema le contesta solo (EnlaceVendedor::pidioSuEnlace) --}}
            <details>
                <summary>Perdí el enlace de mi página. ¿Cómo lo recupero?</summary>
                <p>Escríbenos desde el celular con el que nos dejas tus paquetes: <a href="{{ \App\Services\EnlaceVendedor::urlPedirEnlace() }}" target="_blank" rel="noopener">pedir mi enlace por WhatsApp</a>. Te lo enviamos al momento.</p>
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
