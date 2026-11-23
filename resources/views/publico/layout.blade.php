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


        $titulo = $s['nombre'] . ' | Logística, almacenamiento y entrega de paquetes en Cochabamba';
        $descripcion = 'Custodia de encomiendas, almacenamiento de productos y entrega de pedidos a domicilio en Cochabamba. ' . $s['direccion'] . '.';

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

        // Datos del negocio para los buscadores (Google muestra con esto la ficha del local)
        $ficha = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'LocalBusiness',
            'name' => $s['nombre'],
            'description' => $descripcion,
            'url' => route('inicio'),
            'image' => asset('img/sitio/compartir.jpg'),
            'telephone' => '+' . $s['whatsapp'],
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
    @endphp

    <title>@yield('titulo', $titulo)</title>
    <meta name="description" content="@yield('descripcion', $descripcion)">
    <meta name="theme-color" content="#001147">
    <link rel="canonical" href="{{ url()->current() }}">

    <meta property="og:site_name" content="{{ $s['nombre'] }}">
    <meta property="og:title" content="@yield('titulo', $s['nombre'] . ' | ' . $s['eslogan'])">
    <meta property="og:description" content="@yield('descripcion', $descripcion)">
    <meta property="og:type" content="website">
    <meta property="og:locale" content="es_BO">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:image" content="{{ asset('img/sitio/compartir.jpg') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta name="twitter:card" content="summary_large_image">

    <link rel="icon" type="image/png" href="{{ asset('img/pwa/icono-192.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('img/pwa/apple-touch-icon.png') }}">
    <link rel="preload" href="{{ asset('fonts/archivo-latin-wdth-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="{{ $v('css/sitio.css') }}">
    {{-- Lo de las páginas nuevas: el recorrido animado, los videos, las tarifas por tamaño --}}
    <link rel="stylesheet" href="{{ $v('css/sitio-paginas.css') }}">
    {{-- Lo propio de una página (el seguimiento del paquete trae el suyo y, con el paquete en camino, el mapa) --}}
    @stack('cabeza')

    {{-- Marca que hay JavaScript antes de pintar, para que el menú del celular no parpadee --}}
    <script>document.documentElement.classList.add('js');</script>
    {{-- La demo (App\Support\Demo): sin buscadores, y los enlaces a WhatsApp no salen --}}
    @if (\App\Support\Demo::activo())
        @include('demo.head')
    @endif
    <script type="application/ld+json">{!! json_encode($ficha, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
</head>
<body>
    @if (\App\Support\Demo::activo())
        <div class="eb-demo-franja" role="note"><span><strong>Demo</strong> con datos inventados. El sistema está en <a href="{{ url('/admin') }}">el panel</a>.</span></div>
    @endif
    <a class="saltar" href="#contenido">Saltar al contenido</a>

    <header class="cabecera">
        <div class="contenedor cabecera__fila">
            <a class="marca" href="{{ route('inicio') }}" aria-label="{{ $s['nombre'] }}, ir al inicio">
                <img src="{{ $v('img/sitio/isotipo.webp') }}" alt="" width="40" height="40">
                <span>Encarbox</span>
            </a>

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
        </div>
    </header>

    <main id="contenido">
        @yield('contenido')
    </main>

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

    @include('publico.parciales.redes')

    {{-- Si el archivo no llega a cargar, se quita la marca "js" y el menú del celular queda a la vista --}}
    <script src="{{ $v('js/sitio.js') }}" defer onerror="document.documentElement.classList.remove('js')"></script>
    <script src="{{ $v('js/sitio-paginas.js') }}" defer></script>
    @stack('guiones')
</body>
</html>
