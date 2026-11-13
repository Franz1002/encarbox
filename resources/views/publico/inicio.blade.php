@extends('publico.layout')

@section('contenido')
@php
    $s = config('encarbox.sitio');
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));

    $costo = (float) config('encarbox.costo_por_defecto', 3);
    $tarifa = $costo == (int) $costo ? (int) $costo : number_format($costo, 2);
    $dias = (int) config('encarbox.periodo_dias', 7);
    $plazo = (int) ($s['plazo_custodia_dias'] ?? 30);
    $abandono = (int) ($s['plazo_abandono_dias'] ?? 15);
    $tope = (int) ($s['tope_sin_valor_bs'] ?? 100);

    // "Calle Colombia #235, entre calles…" y "Lunes a sábado, de 8:00…" se muestran en dos líneas
    [$calle, $entre] = array_pad(explode(', ', $s['direccion'], 2), 2, '');
    [$diasAtencion, $horas] = array_pad(explode(', ', $s['horario'], 2), 2, '');

    $wa = fn (string $texto) => 'https://wa.me/' . $s['whatsapp'] . '?text=' . rawurlencode($texto);
    $waPersonas = $wa('Hola, quisiera consultar sobre la custodia de un paquete.');
    $waNegocios = $wa('Hola, tengo un negocio y quisiera cotizar el almacenamiento y la entrega de mis pedidos.');
    $waDomicilio = $wa('Hola, quisiera que me lleven un paquete a domicilio.');
@endphp

{{-- Portada --}}
<section class="portada">
    <div class="contenedor portada__fila">
        <div class="portada__texto">
            <p class="portada__lugar">
                @include('publico.parciales.icono', ['nombre' => 'pin'])
                Cochabamba, Bolivia
            </p>
            <h1>
                <span class="portada__frase">Logística</span>
                <span class="portada__frase">y entrega</span>
                <span class="portada__frase">de paquetes</span>
                <span class="portada__frase portada__frase--lugar">en Cochabamba</span>
            </h1>
            <p class="portada__eslogan">{{ $s['eslogan'] }}</p>
            <p class="portada__resumen">
                Guardamos encomiendas, almacenamos los productos de tu negocio y entregamos tus pedidos
                a domicilio o con retiro en oficina.
            </p>
            <div class="acciones">
                <a class="boton" href="#negocios">Tengo un negocio</a>
                <a class="boton boton--borde" href="#como-funciona">Dejar o retirar un paquete</a>
            </div>
        </div>

        <div class="portada__figura">
            <div class="portada__caja">
                <img src="{{ $v('img/sitio/isotipo-grande.webp') }}" alt="" width="300" height="300" fetchpriority="high">
            </div>
            <p class="portada__ficha portada__ficha--aviso">
                @include('publico.parciales.icono', ['nombre' => 'mensaje'])
                Aviso al destinatario
            </p>
            <p class="portada__ficha portada__ficha--retiro">
                @include('publico.parciales.icono', ['nombre' => 'escudo'])
                Retiro con código
            </p>
            @include('publico.parciales.comprobante')
        </div>
    </div>

    <div class="contenedor">
        <dl class="datos">
            <div>
                @include('publico.parciales.icono', ['nombre' => 'reloj'])
                <dt>{{ $diasAtencion }}</dt>
                <dd>{{ $horas }}</dd>
            </div>
            <div>
                @include('publico.parciales.icono', ['nombre' => 'pin'])
                <dt>{{ $calle }}</dt>
                <dd>{{ $entre }}</dd>
            </div>
            <div>
                @include('publico.parciales.icono', ['nombre' => 'caja'])
                <dt>Desde Bs {{ $tarifa }}</dt>
                <dd>por cada {{ $dias }} días de custodia</dd>
            </div>
            <div>
                @include('publico.parciales.icono', ['nombre' => 'camion'])
                <dt>Entrega a domicilio</dt>
                <dd>o retiro en oficina</dd>
            </div>
        </dl>
    </div>
</section>

{{-- Servicios --}}
<section class="seccion" id="servicios">
    <div class="contenedor">
        <header class="seccion__titulo">
            <h2>Nuestros servicios</h2>
            <p>Soluciones para personas, emprendedores y empresas (B2B y B2C).</p>
        </header>

        <div class="servicios">
            <article class="servicio">
                <p class="servicio__para">Para personas</p>
                <h3>Custodia de encomiendas</h3>
                <p>
                    Deja un paquete para otra persona. Lo guardamos con seguridad y el destinatario
                    lo retira con su código o pide que se lo llevemos.
                </p>
                <ul class="lista">
                    <li>Quien deja el paquete no paga nada.</li>
                    <li>Avisamos al destinatario por WhatsApp.</li>
                    <li>Retiro en oficina o entrega a domicilio.</li>
                </ul>
                <a class="enlace" href="#como-funciona">Ver cómo funciona</a>
            </article>

            <article class="servicio servicio--negocios">
                <p class="servicio__para">Para negocios</p>
                <h3>Almacenamiento y entrega de pedidos</h3>
                <p>
                    Recibimos y almacenamos tus productos, y llevamos cada pedido a tus clientes
                    en Cochabamba.
                </p>
                <ul class="lista">
                    <li>Tus productos ordenados y listos para salir.</li>
                    <li>Entrega a domicilio o retiro en nuestra oficina.</li>
                    <li>Precio según tu volumen de productos y pedidos.</li>
                </ul>
                <a class="enlace" href="#negocios">Ver ventajas</a>
            </article>
        </div>
    </div>
</section>

{{-- Para negocios --}}
<section class="seccion seccion--azul" id="negocios">
    <div class="contenedor">
        <header class="seccion__titulo">
            <h2>Ventajas para tu negocio</h2>
            <p>{{ $s['eslogan'] }}</p>
        </header>

        <ol class="flujo">
            <li>
                <h3>Impulsa tus ventas</h3>
                <p>Concéntrate en vender. Nosotros llevamos tus pedidos a tus clientes.</p>
            </li>
            <li>
                <h3>Recibimos y almacenamos</h3>
                <p>Tus productos organizados y listos para cada pedido.</p>
            </li>
            <li>
                <h3>Entregamos tus pedidos</h3>
                <p>A domicilio o con retiro en nuestra oficina, como prefiera tu cliente.</p>
            </li>
        </ol>

        <div class="cotizar">
            <div>
                <h3>Logística que impulsa tu empresa</h3>
                <p>Cuéntanos qué vendes y cuántos pedidos manejas, y te pasamos una cotización.</p>
            </div>
            <a class="boton" href="{{ $waNegocios }}" target="_blank" rel="noopener">
                @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                Cotizar por WhatsApp
            </a>
        </div>
    </div>
</section>

{{-- Cómo funciona (personas) --}}
<section class="seccion" id="como-funciona">
    <div class="contenedor">
        <header class="seccion__titulo">
            <h2>Cómo funciona la custodia</h2>
            <p>Tres pasos, sin complicaciones.</p>
        </header>

        <ol class="pasos">
            <li>
                <h3>Dejas tu paquete</h3>
                <p>Lo traes a nuestra oficina y te damos un comprobante con el código de retiro.</p>
            </li>
            <li>
                <h3>Avisamos al destinatario</h3>
                <p>Le informamos que su paquete está listo para que lo recoja.</p>
            </li>
            <li>
                <h3>Lo retira con su código</h3>
                <p>El destinatario presenta su código y su número de celular y se lleva su paquete.</p>
            </li>
        </ol>

        <aside class="domicilio">
            @include('publico.parciales.icono', ['nombre' => 'camion'])
            <div>
                <h3>¿Prefieres recibirlo en casa?</h3>
                <p>
                    El destinatario puede pedir la entrega a domicilio por WhatsApp. Le informamos el costo
                    según la zona, paga por adelantado con QR y lo llevamos el siguiente día hábil.
                </p>
            </div>
            <a class="enlace" href="{{ $waDomicilio }}" target="_blank" rel="noopener">Pedir entrega a domicilio</a>
        </aside>
    </div>
</section>

{{-- Tarifas --}}
<section class="seccion seccion--papel" id="tarifas">
    <div class="contenedor tarifas">
        <div>
            <header class="seccion__titulo">
                <h2>Tarifas</h2>
                <p>En la custodia, quien deja el paquete no paga nada. El almacenaje lo paga el destinatario al retirar.</p>
            </header>
            <p class="tarifas__ejemplo">
                Cada período de {{ $dias }} días que empieza se cobra completo: del día 1 al {{ $dias }} se paga
                un período, y del día {{ $dias + 1 }} al {{ $dias * 2 }}, dos.
            </p>
        </div>

        {{-- La lista de precios va como un recibo: es el papel con el que el cliente ya nos conoce --}}
        <div class="tarifario">
            <dl>
                <div>
                    <dt>Almacenaje <small>Por cada {{ $dias }} días. Puede variar según el tamaño del paquete.</small></dt>
                    <dd class="tarifario__precio">Bs {{ $tarifa }}</dd>
                </div>
                <div>
                    <dt>Entrega a domicilio <small>El costo se informa antes de la entrega.</small></dt>
                    <dd>Según la zona</dd>
                </div>
                <div>
                    <dt>Negocios <small>Según el volumen de productos y pedidos.</small></dt>
                    <dd><a class="enlace" href="{{ $waNegocios }}" target="_blank" rel="noopener">Pide tu cotización</a></dd>
                </div>
            </dl>
        </div>
    </div>
</section>

{{-- Preguntas frecuentes: las respuestas resumen los términos del servicio --}}
<section class="seccion" id="preguntas">
    <div class="contenedor preguntas">
        <header class="seccion__titulo">
            <h2>Preguntas frecuentes</h2>
            <p>
                Lo esencial, en corto.
                @if (Route::has('terminos'))
                    El detalle está en los <a class="enlace" href="{{ route('terminos') }}">términos del servicio</a>.
                @endif
            </p>
        </header>

        <div class="preguntas__lista">
            {{-- La primera va abierta: muestra que las demás también se abren --}}
            <details open>
                <summary>¿Qué necesito para retirar un paquete?</summary>
                <p>
                    El código de retiro y el número de celular del destinatario. Otra persona puede retirarlo
                    en su nombre si presenta ambos datos.
                </p>
            </details>
            <details>
                <summary>¿Cuánto cuesta y quién paga?</summary>
                <p>
                    Quien deja el paquete no paga nada. El destinatario paga Bs {{ $tarifa }} por cada período
                    de {{ $dias }} días al retirar. La tarifa puede variar según el tamaño del paquete.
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
                <summary>¿Pueden llevarlo a domicilio?</summary>
                <p>
                    Sí, en Cochabamba. El costo depende de la zona y se informa antes de la entrega.
                    Se paga por adelantado con QR y entregamos el siguiente día hábil, de lunes a sábado.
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

{{-- Ubicación --}}
<section class="seccion seccion--papel" id="ubicacion">
    <div class="contenedor ubicacion">
        <div>
            <header class="seccion__titulo">
                <h2>Dónde estamos</h2>
                <p>{{ $s['direccion'] }}, Cochabamba.</p>
            </header>

            <dl class="contacto">
                <div>
                    <dt>Horario de atención</dt>
                    <dd>{{ $s['horario'] }}</dd>
                </div>
                <div>
                    <dt>WhatsApp</dt>
                    <dd>
                        @foreach ($s['telefonos'] as $tel)
                            <a class="enlace" href="https://wa.me/591{{ $tel }}" target="_blank" rel="noopener">{{ $tel }}</a>@if (! $loop->last) y @endif
                        @endforeach
                    </dd>
                </div>
            </dl>

            <div class="acciones">
                <a class="boton" href="{{ $waPersonas }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                    Escribir por WhatsApp
                </a>
                <a class="boton boton--oscuro" href="{{ $s['mapa_url'] }}" target="_blank" rel="noopener">Cómo llegar</a>
            </div>
        </div>

        <figure class="mapa">
            <a href="{{ $s['mapa_url'] }}" target="_blank" rel="noopener" aria-label="Abrir la ubicación de Encarbox en Google Maps">
                <img src="{{ $v('img/sitio/mapa-oficina.webp') }}" alt="Mapa del centro de Cochabamba: la oficina de Encarbox está sobre la calle Colombia, una cuadra al norte de la avenida Heroínas y cerca de la plaza Colón."
                     width="1200" height="800" loading="lazy">
            </a>
            <figcaption>
                Mapa: <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">© OpenStreetMap</a>
                y <a href="https://openmaptiles.org/" target="_blank" rel="noopener">© OpenMapTiles</a>
            </figcaption>
        </figure>
    </div>
</section>
@endsection
