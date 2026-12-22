<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @php
        $s = config('encarbox.sitio');
        $oficina = config('encarbox.oficina');
        $redes = array_filter($s['redes'] ?? []);

        // ?v= cambia cuando cambia el archivo, así el navegador no muestra una versión vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));

        // Una página privada (la de un vendedor: @section('privada')) va con la cabecera y el pie simples: el logo y
        // WhatsApp arriba, y abajo un pie corto. Sin el menú del sitio ni el botón flotante, que son para clientes nuevos
        // (27 de noviembre, a pedido de Franz). Con @section('whatsapp_texto'), el botón abre el mensaje ya escrito
        $privada = trim($__env->yieldContent('privada')) !== '';
        // @section('…', '…') guarda el texto ya escapado para HTML: aquí va en un enlace, así que se lo vuelve a texto
        $whatsappTexto = html_entity_decode(trim($__env->yieldContent('whatsapp_texto')), ENT_QUOTES | ENT_HTML5, 'UTF-8');


        // Navidad y Año Nuevo (App\Support\Fiestas). Las luces y el gorrito van en todo el sitio; el saludo, en el inicio
        // y en lo que abren los clientes y las vendedoras; la nieve y los fuegos, solo en el inicio (1A y 2A, 22 de
        // diciembre). Donde se marca la entrega y se paga (ubicacion.blade.php) no va nada: @section('sin_fiesta')
        $fiesta = trim($__env->yieldContent('sin_fiesta')) === ''
            ? \App\Support\Fiestas::hoy(is_string(request()->query('fiesta')) ? request()->query('fiesta') : null)
            : null;
        $deUsted = $privada || request()->routeIs('seguimiento', 'seguimiento.*');
        $conSaludo = $fiesta && (request()->routeIs('inicio') || $deUsted);

        // Lo que muestra Google del inicio, con lo que busca la gente (27 de noviembre, a pedido de Franz): encomiendas,
        // entrega a domicilio, tiendas en línea y guardar productos. Cada página tiene el suyo (@section)
        $titulo = $s['nombre'] . ': encomiendas y entregas a domicilio en Cochabamba';
        $descripcion = 'Guardamos encomiendas y paquetes en Cochabamba, con retiro en oficina o entrega a domicilio. Almacén y entregas para tiendas en línea. Calle Colombia #235.';

        // El menú: una página por tema (nombre de la ruta => texto)
        $menu = [
            'servicios' => 'Servicios',
            'vendedores' => 'Para vendedores',
            'como-funciona' => 'Cómo funciona',
            'tarifas' => 'Tarifas',
            'como-llegar' => 'Cómo llegar',
            // Desde el 18 de noviembre: el destinatario ve dónde está su paquete (SeguimientoController)
            'seguimiento' => 'Seguir mi paquete',
        ];

        // Datos del negocio para los buscadores (Google muestra con esto la ficha del local). Desde el 27 de noviembre,
        // también los servicios con su precio desde, la ciudad donde trabaja y, en el inicio, el nombre del sitio
        $precioDesde = fn (string $nombre, string $detalle, int|float|null $bs): array => array_filter([
            '@type' => 'Offer',
            'itemOffered' => ['@type' => 'Service', 'name' => $nombre, 'description' => $detalle],
            'priceSpecification' => $bs !== null ? ['@type' => 'PriceSpecification', 'minPrice' => $bs, 'priceCurrency' => 'BOB'] : null,
        ]);
        $ficha = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'LocalBusiness',
            '@id' => route('inicio') . '#negocio',
            'name' => $s['nombre'],
            'description' => $descripcion,
            'url' => route('inicio'),
            'image' => asset('img/sitio/compartir.jpg'),
            'logo' => asset('img/pwa/icono-512.png'),
            'telephone' => '+' . $s['whatsapp'],
            'areaServed' => ['@type' => 'City', 'name' => 'Cochabamba'],
            'priceRange' => 'Desde Bs ' . collect($s['tarifas'] ?? [])->min('bs'),
            'hasOfferCatalog' => [
                '@type' => 'OfferCatalog',
                'name' => 'Servicios de ' . $s['nombre'],
                'itemListElement' => [
                    $precioDesde('Custodia y almacenaje de encomiendas', 'Guardamos el paquete hasta que lo recojan, por cada ' . config('encarbox.periodo_dias') . ' días según el tamaño.', collect($s['tarifas'] ?? [])->min('bs')),
                    $precioDesde('Entrega a domicilio en Cochabamba', 'Llevamos el paquete a la puerta del cliente, con el almacenaje incluido.', (float) \App\Services\CotizarDomicilio::desde()),
                    $precioDesde('Recojo y entregas para tiendas en línea', 'Recogemos los pedidos de los vendedores (sin costo desde ' . \App\Services\RecojoGratis::desde() . ' pedidos) y avisamos a cada cliente por WhatsApp.', null),
                ],
            ],
            'address' => [
                '@type' => 'PostalAddress',
                'streetAddress' => $s['direccion'],
                'addressLocality' => 'Cochabamba',
                'addressCountry' => 'BO',
            ],
            'geo' => $oficina ? [
                '@type' => 'GeoCoordinates',
                'latitude' => $oficina['lat'],
                'longitude' => $oficina['lng'],
            ] : null,
            'openingHoursSpecification' => array_map(fn (array $h): array => [
                '@type' => 'OpeningHoursSpecification',
                'dayOfWeek' => $h['semana'],
                'opens' => $h['abre'],
                'closes' => $h['cierra'],
            ], $s['horarios'] ?? []) ?: null,
            'sameAs' => array_values($redes) ?: null,
        ]);

        // El nombre del sitio, para el inicio. Va aquí y no en la etiqueta de abajo: fuera de @php, Blade toma
        // «@context» como una instrucción suya y rompe el texto
        // La dirección de esta página para Google, siempre con el nombre de APP_URL (encarbox.org, sin www.),
        // aunque se haya entrado por otro: así una copia de la página nunca dice «la buena soy yo»
        $raiz = rtrim((string) config('app.url'), '/');
        $camino = request()->path();
        $canonica = $raiz === '' ? url()->current() : $raiz . ($camino === '/' ? '' : '/' . $camino);

        $sitioWeb = ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => $s['nombre'], 'url' => route('inicio')];
    @endphp

    <title>@yield('titulo', $titulo)</title>
    <meta name="description" content="@yield('descripcion', $descripcion)">
    <meta name="theme-color" content="#001147">
    <link rel="canonical" href="{{ $canonica }}">

    <meta property="og:site_name" content="{{ $s['nombre'] }}">
    <meta property="og:title" content="@yield('titulo', $s['nombre'] . ' | ' . $s['eslogan'])">
    <meta property="og:description" content="@yield('descripcion', $descripcion)">
    <meta property="og:type" content="website">
    <meta property="og:locale" content="es_BO">
    <meta property="og:url" content="{{ $canonica }}">
    <meta property="og:image" content="{{ asset('img/sitio/compartir.jpg') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta name="twitter:card" content="summary_large_image">

    {{-- La página de un vendedor con logo lleva el suyo (App\Services\LogoVendedor) --}}
    <link rel="icon" type="image/png" href="@yield('icono', asset('img/pwa/icono-192.png'))">
    <link rel="apple-touch-icon" href="@yield('icono_apple', asset('img/pwa/apple-touch-icon.png'))">
    <link rel="preload" href="{{ asset('fonts/archivo-latin-wdth-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="{{ $v('css/sitio.css') }}">
    {{-- Lo de las páginas nuevas: el recorrido animado, los videos, las tarifas por tamaño --}}
    <link rel="stylesheet" href="{{ $v('css/sitio-paginas.css') }}">
    @if ($fiesta)
        <link rel="stylesheet" href="{{ $v('css/fiestas.css') }}">
    @endif
    {{-- Lo propio de una página (el seguimiento del paquete trae el suyo y, con el paquete en camino, el mapa) --}}
    @stack('cabeza')

    {{-- Marca que hay JavaScript antes de pintar, para que el menú del celular no parpadee --}}
    <script>document.documentElement.classList.add('js');</script>
    {{-- La demo (App\Support\Demo): sin buscadores, y los enlaces a WhatsApp no salen --}}
    @if (\App\Support\Demo::activo())
        @include('demo.head')
    @endif
    {{-- La ficha del negocio, solo en las páginas públicas (las del mapa del sitio): el seguimiento de un paquete y la
         página de un vendedor son privados, no van a Google y no muestran montos --}}
    @if (request()->routeIs(array_keys(\App\Http\Controllers\BuscadoresController::PAGINAS)))
        <script type="application/ld+json">{!! json_encode($ficha, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
    @endif
    {{-- En el inicio, el nombre del sitio: Google lo muestra arriba de cada resultado («Encarbox») --}}
    @if (request()->routeIs('inicio'))
        <script type="application/ld+json">{!! json_encode($sitioWeb, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
    @endif
</head>
<body @if ($fiesta) data-fiesta="{{ $fiesta }}" @endif>
    @if (\App\Support\Demo::activo())
        <div class="eb-demo-franja" role="note"><span><strong>Demo</strong> con datos inventados. El sistema está en <a href="{{ url('/admin') }}">el panel</a>.</span></div>
    @endif
    <a class="saltar" href="#contenido">Saltar al contenido</a>

    <header class="cabecera @if ($privada) cabecera--privada @endif">
        <div class="contenedor cabecera__fila">
            <a class="marca" href="{{ route('inicio') }}" aria-label="{{ $s['nombre'] }}, ir al inicio">
                <img src="{{ $v('img/sitio/isotipo.webp') }}" alt="" width="40" height="40">
                <span>Encarbox</span>
            </a>

            @if ($privada)
                {{-- Una página privada: solo WhatsApp, sin el menú del sitio (y lo que agregue la página, como la
                     campanita de los avisos del vendedor) --}}
                @stack('cabecera_privada')
                <a class="boton boton--chico cabecera__whatsapp" href="https://wa.me/{{ $s['whatsapp'] }}{{ $whatsappTexto !== '' ? '?text=' . rawurlencode($whatsappTexto) : '' }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                    WhatsApp
                </a>
            @else
                <button class="cabecera__boton-menu" type="button" aria-expanded="false" aria-controls="menu" data-menu-boton>
                    <span class="cabecera__rayas" aria-hidden="true"></span>
                    <span class="solo-lectores">Menú</span>
                </button>

                <nav class="menu" id="menu" aria-label="Principal" data-menu>
                    <ul>
                        @foreach ($menu as $id => $texto)
                            <li><a href="{{ route($id) }}" @if (request()->routeIs($id, $id . '.*')) aria-current="page" @endif>{{ $texto }}</a></li>
                        @endforeach
                    </ul>
                    <a class="boton boton--chico" href="https://wa.me/{{ $s['whatsapp'] }}" target="_blank" rel="noopener">
                        @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                        WhatsApp
                    </a>
                </nav>
            @endif
        </div>
        @if ($fiesta)
            <div class="fiesta-luces" aria-hidden="true"><i></i><i></i></div>
        @endif
    </header>

    @if ($conSaludo)
        <p class="fiesta-saludo">{{ \App\Support\Fiestas::saludo($fiesta, $deUsted) }}</p>
    @endif

    <main id="contenido">
        @yield('contenido')
    </main>

    @if ($privada)
    {{-- El pie corto de una página privada: dónde y cuándo, WhatsApp y lo legal --}}
    <footer class="pie pie--simple">
        <div class="contenedor pie__simple">
            <p>{{ $s['direccion'] }}, Cochabamba · @foreach ($s['horarios'] as $h){{ $h['dias'] }}, {{ $h['horas'] }}@if (! $loop->last) · @endif @endforeach</p>
            <p>
                @foreach ($s['telefonos'] as $tel)
                    <a href="https://wa.me/591{{ $tel }}" target="_blank" rel="noopener">WhatsApp {{ $tel }}</a> ·
                @endforeach
                @if (Route::has('terminos')) <a href="{{ route('terminos') }}">Términos</a> · @endif
                @if (Route::has('privacidad')) <a href="{{ route('privacidad') }}">Privacidad</a> · @endif
                © {{ date('Y') }} {{ $s['nombre'] }}
            </p>
        </div>
    </footer>
    @else
    <footer class="pie">
        <div class="contenedor pie__columnas">
            <div class="pie__marca">
                <a class="marca" href="{{ route('inicio') }}" aria-label="{{ $s['nombre'] }}, ir al inicio">
                    <img src="{{ $v('img/sitio/isotipo.webp') }}" alt="" width="40" height="40" loading="lazy">
                    <span>Encarbox</span>
                </a>
                <p>{{ $s['lema'] }} en Cochabamba.</p>
                <p class="pie__eslogan">{{ $s['eslogan'] }}</p>
            </div>

            <nav aria-label="Secciones del sitio">
                <h2>El sitio</h2>
                <ul>
                    @foreach ($menu as $id => $texto)
                        <li><a href="{{ route($id) }}">{{ $texto }}</a></li>
                    @endforeach
                </ul>
            </nav>

            <div>
                @if ($redes)
                    <h2>Redes</h2>
                    <ul>
                        @foreach ($redes as $nombre => $url)
                            <li><a href="{{ $url }}" target="_blank" rel="noopener">{{ $nombre }}</a></li>
                        @endforeach
                    </ul>
                @endif

                <h2 @class(['pie__segundo' => (bool) $redes])>Legal</h2>
                <ul>
                    @if (Route::has('terminos')) <li><a href="{{ route('terminos') }}">Términos del servicio</a></li> @endif
                    @if (Route::has('privacidad')) <li><a href="{{ route('privacidad') }}">Política de privacidad</a></li> @endif
                </ul>
            </div>

            <div class="pie__contacto">
                <h2>Contacto</h2>
                <ul>
                    <li>{{ $s['direccion'] }}, Cochabamba</li>
                    @foreach ($s['horarios'] as $h)
                        <li>{{ $h['dias'] }}, {{ $h['horas'] }}</li>
                    @endforeach
                    @foreach ($s['telefonos'] as $tel)
                        <li><a href="https://wa.me/591{{ $tel }}" target="_blank" rel="noopener">WhatsApp {{ $tel }}</a></li>
                    @endforeach
                </ul>
            </div>
        </div>

        <div class="contenedor pie__legal">
            <p>© {{ date('Y') }} {{ $s['nombre'] }}. Todos los derechos reservados.</p>
            @if ($s['titular_legal'] || $s['nit'])
                <p>
                    @if ($s['titular_legal']) Titular: {{ $s['titular_legal'] }}. @endif
                    @if ($s['nit']) NIT {{ $s['nit'] }}. @endif
                </p>
            @endif
        </div>
    </footer>
    @endif

    @unless ($privada)
        @include('publico.parciales.redes')
    @endunless

    {{-- Si el archivo no llega a cargar, se quita la marca "js" y el menú del celular queda a la vista --}}
    <script src="{{ $v('js/sitio.js') }}" defer onerror="document.documentElement.classList.remove('js')"></script>
    <script src="{{ $v('js/sitio-paginas.js') }}" defer></script>
    @if ($fiesta && request()->routeIs('inicio'))
        <script src="{{ $v('js/fiestas.js') }}" defer></script>
    @endif
    @stack('guiones')
</body>
</html>
