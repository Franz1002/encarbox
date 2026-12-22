@extends('publico.layout')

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

    // "Calle Colombia #235, entre calles…" se muestra en dos líneas
    [$calle, $entre] = array_pad(explode(', ', $s['direccion'], 2), 2, '');
    // El horario: el primer tramo arriba y los demás debajo («Sábados, de 9:00 a 17:00 · Domingos, de 9:00 a 14:00»)
    $primerTramo = $s['horarios'][0] ?? null;
    $otrosTramos = array_slice($s['horarios'], 1);
@endphp

{{-- Portada: la promesa y, al lado, el recorrido de un paquete andando --}}
<section class="portada portada--recorrido" data-portada>
    <div class="contenedor portada__fila">
        <div class="portada__texto">
            <p class="portada__lugar">
                @include('publico.parciales.icono', ['nombre' => 'pin'])
                Encomiendas y entregas en Cochabamba
            </p>
            <h1>
                <span class="portada__frase">Tú vendes,</span>
                <span class="portada__frase">nosotros</span>
                <span class="portada__frase portada__frase--lugar">entregamos.</span>
            </h1>
            <p class="portada__resumen">
                Recibimos tus paquetes, avisamos a cada cliente por WhatsApp y se los entregamos
                en nuestra oficina o en la puerta de su casa.
            </p>
            <div class="acciones">
                <a class="boton" href="{{ route('vendedores') }}">Soy vendedor</a>
                <a class="boton boton--borde" href="{{ route('como-funciona') }}">Espero un paquete</a>
            </div>
            {{-- «¿Dónde está mi paquete?» (22 de diciembre, a pedido de Franz, 1A): los mismos datos y el mismo camino que
                 «Seguir mi paquete», con su freno de intentos (SeguimientoController). Si algo está mal, sigue allá, con
                 lo que ya escribió --}}
            <form class="mi-paquete" method="post" action="{{ route('seguimiento.consultar') }}" aria-labelledby="mi-paquete-titulo">
                @csrf
                <h2 class="mi-paquete__titulo" id="mi-paquete-titulo">¿Dónde está mi paquete?</h2>
                <div class="mi-paquete__campo">
                    <label for="mi-paquete-codigo">Número de paquete</label>
                    <input id="mi-paquete-codigo" class="mi-paquete__codigo" name="codigo" type="text" placeholder="ENB-K3A7UV" maxlength="12"
                           autocomplete="off" autocapitalize="characters" spellcheck="false" enterkeyhint="next" required>
                </div>
                <div class="mi-paquete__campo">
                    <label for="mi-paquete-digitos">Últimos 4 de tu celular</label>
                    <input id="mi-paquete-digitos" class="mi-paquete__digitos" name="digitos" type="text" inputmode="numeric" pattern="[0-9]{4}"
                           title="Los últimos 4 dígitos de tu celular" maxlength="4" placeholder="4567" autocomplete="off" enterkeyhint="go" required>
                </div>
                <button class="boton" type="submit">Ver mi paquete</button>
                <p class="mi-paquete__ayuda">El número está en el WhatsApp que te mandamos y en el ticket.</p>
            </form>
            {{-- El precio en el mapa (22 de diciembre, 2A): en Tarifas, para que el inicio cargue rápido --}}
            <a class="portada__cotizar" href="{{ route('tarifas') }}#cotizar">
                @include('publico.parciales.icono', ['nombre' => 'pin'])
                ¿Cuánto cuesta llevarlo a mi casa?
            </a>
        </div>

        @include('publico.parciales.recorrido')
    </div>

    <div class="contenedor">
        <dl class="datos">
            <div>
                @include('publico.parciales.icono', ['nombre' => 'reloj'])
                <dt>{{ $primerTramo['dias'] ?? '' }}, {{ $primerTramo['horas'] ?? '' }}</dt>
                <dd>@foreach ($otrosTramos as $h){{ $h['dias'] }}, {{ $h['horas'] }}@if (! $loop->last) · @endif @endforeach</dd>
            </div>
            <div>
                @include('publico.parciales.icono', ['nombre' => 'pin'])
                <dt>{{ $calle }}</dt>
                <dd>{{ $entre }}</dd>
            </div>
            <div>
                @include('publico.parciales.icono', ['nombre' => 'tienda'])
                <dt>Retiro en oficina desde Bs {{ $desde }}</dt>
                <dd>lo paga quien recibe</dd>
            </div>
            <div>
                @include('publico.parciales.icono', ['nombre' => 'camion'])
                <dt>A domicilio desde Bs {{ $domicilio }}</dt>
                <dd>con pago por QR</dd>
            </div>
        </dl>
    </div>
</section>

@include('publico.parciales.proxima-sucursal')

{{-- Qué hacemos --}}
<section class="seccion">
    <div class="contenedor">
        <header class="seccion__titulo" data-aparece>
            <h2>Un paquete, tres formas de ayudarte</h2>
            <p>Para quien vende por redes, para quien manda algo a otra persona y para quien lo espera.</p>
        </header>

        <div class="trio">
            <article class="trio__item" data-aparece>
                @include('publico.parciales.icono', ['nombre' => 'tienda'])
                <h3>Custodia y retiro en oficina</h3>
                <p>Dejas el paquete, lo guardamos y tu cliente lo retira con su número de paquete y su celular. Tú no pagas nada.</p>
            </article>
            <article class="trio__item" data-aparece>
                @include('publico.parciales.icono', ['nombre' => 'camion'])
                <h3>Entrega a domicilio</h3>
                <p>Tu cliente manda su ubicación por WhatsApp, paga con QR y recibe el paquete en la puerta de su casa.</p>
            </article>
            <article class="trio__item" data-aparece>
                @include('publico.parciales.icono', ['nombre' => 'casa'])
                <h3>Recojo sin costo</h3>
                <p>Si juntas {{ $recojo }} pedidos o más, pasamos por tu casa o tu tienda a recogerlos. Gratis. Con menos, lo coordinamos.</p>
            </article>
        </div>

        <p class="seccion__sigue" data-aparece><a class="enlace" href="{{ route('servicios') }}">Ver los servicios en detalle</a></p>
    </div>
</section>

{{-- Para vendedores: el texto y, al lado, el video de cómo viaja un paquete (28 de noviembre) --}}
<section class="seccion seccion--azul">
    <div class="contenedor mitades mitades--video">
        <div data-aparece>
            <header class="seccion__titulo">
                <h2>Más tiempo para vender</h2>
                <p>Deja de cruzar la ciudad con cada pedido. Tú empacas; del resto nos encargamos nosotros.</p>
            </header>
            <ul class="lista lista--clara">
                <li>Recogemos tus pedidos sin costo desde {{ $recojo }} paquetes.@if ($recojoAclara) {{ $recojoAclara }}@endif</li>
                <li>Cada cliente recibe su aviso por WhatsApp, con su ticket.</li>
                <li>El almacenaje y el domicilio los paga quien recibe.</li>
                <li>Te queda un comprobante con todos tus paquetes.</li>
            </ul>
            <div class="acciones">
                <a class="boton" href="{{ route('vendedores') }}">Ver cómo trabajamos con vendedores</a>
            </div>
        </div>
        <div data-aparece>
            @include('publico.parciales.video', [
                'archivo' => 'operacion',
                'portada' => 'video-operacion.webp',
                'titulo' => 'Video: así viaja tu paquete con Encarbox, de la oficina a la puerta de tu cliente',
                'pie' => 'Así viaja un paquete, de tu tienda a la puerta de tu cliente.',
            ])
        </div>
    </div>
</section>

{{-- Tarifas, en corto --}}
<section class="seccion seccion--papel">
    <div class="contenedor">
        <header class="seccion__titulo" data-aparece>
            <h2>Precios claros, por tamaño</h2>
            <p>Quien deja el paquete no paga. Quien lo recibe paga al retirarlo, por cada {{ $dias }} días de custodia.</p>
        </header>

        @include('publico.parciales.tamanos')

        <p class="seccion__sigue" data-aparece><a class="enlace" href="{{ route('tarifas') }}">Ver todas las tarifas</a></p>
    </div>
</section>

{{-- Dónde estamos --}}
<section class="seccion">
    <div class="contenedor mitades mitades--video">
        <div data-aparece>
            <header class="seccion__titulo">
                <h2>A dos cuadras del Correo</h2>
                <p>{{ $s['direccion'] }}. {{ $s['horario'] }}.</p>
            </header>
            <figure class="foto foto--ancha">
                <img src="{{ $v('img/sitio/oficina.webp') }}" width="740" height="900" loading="lazy"
                    alt="El frente de la oficina de Encarbox sobre la calle Colombia, con su letrero azul.">
            </figure>
            <div class="acciones">
                <a class="boton boton--oscuro" href="{{ route('como-llegar') }}">Cómo llegar</a>
            </div>
        </div>
        <div data-aparece>
            @include('publico.parciales.video', [
                'archivo' => 'como-llegar',
                'portada' => 'video-como-llegar.webp',
                'titulo' => 'Video: cómo llegar a la oficina de Encarbox desde el Correo',
                'pie' => 'El camino desde el Correo, en medio minuto.',
            ])
        </div>
    </div>
</section>

@include('publico.parciales.llamado', [
    'frase' => '¿Empezamos con tus pedidos de hoy?',
    'texto' => 'Cuéntanos qué vendes y cuántos pedidos tienes. Te respondemos por WhatsApp.',
    'mensaje' => 'Hola, vendo por internet y quisiera trabajar con Encarbox.',
])
@endsection
