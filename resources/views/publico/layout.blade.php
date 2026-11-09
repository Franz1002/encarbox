<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @php $s = config('encarbox.sitio'); @endphp
    <title>@yield('titulo', $s['nombre'].' | Logística, almacenamiento y entrega de paquetes en Cochabamba')</title>
    <meta name="description" content="@yield('descripcion', 'Custodia de encomiendas, almacenamiento de productos y entrega de pedidos a domicilio en Cochabamba. Calle Colombia #235.')">
    <meta name="theme-color" content="#001248">
    <meta property="og:title" content="{{ $s['nombre'] }} | {{ $s['eslogan'] }}">
    <meta property="og:type" content="website">
    <meta property="og:image" content="{{ asset('img/logo-encarbox.png') }}">
    <link rel="icon" href="{{ asset('img/logo-encarbox.png') }}">
    <link rel="stylesheet" href="{{ asset('css/sitio.css') }}">
</head>
<body>
    <header class="cabecera">
        <div class="contenedor">
            <a class="marca" href="{{ route('inicio') }}">ENCARBOX</a>
            <nav class="menu">
                <a href="{{ route('inicio') }}#servicios">Servicios</a>
                <a href="{{ route('inicio') }}#negocios">Para negocios</a>
                <a href="{{ route('inicio') }}#tarifas">Tarifas</a>
                <a href="{{ route('inicio') }}#ubicacion">Ubicación</a>
                <a class="boton chico" href="https://wa.me/{{ $s['whatsapp'] }}">WhatsApp</a>
            </nav>
        </div>
    </header>

    <main>
        @yield('contenido')
    </main>

    <footer class="pie">
        <div class="contenedor">
            <strong>{{ $s['nombre'] }}</strong> · Logística que impulsa tu empresa<br>
            {{ $s['direccion'] }}, Cochabamba<br>
            {{ $s['horario'] }} · WhatsApp {{ implode(' · ', $s['telefonos']) }}

            @php $redes = array_filter($s['redes'] ?? []); @endphp
            @if ($redes)
                <p class="enlaces">
                    @foreach ($redes as $nombre => $url)
                        <a href="{{ $url }}" target="_blank" rel="noopener">{{ $nombre }}</a>
                    @endforeach
                </p>
            @endif

            <p class="enlaces">
                @if (Route::has('privacidad')) <a href="{{ route('privacidad') }}">Política de privacidad</a> @endif
                @if (Route::has('terminos')) <a href="{{ route('terminos') }}">Términos del servicio</a> @endif
                @if (Route::has('contacto')) <a href="{{ route('contacto') }}">Contacto</a> @endif
            </p>

            @if ($s['titular_legal'] || $s['nit'])
                <p class="legal">
                    {{ $s['nombre'] }}
                    @if ($s['titular_legal']) · Titular: {{ $s['titular_legal'] }} @endif
                    @if ($s['nit']) · NIT {{ $s['nit'] }} @endif
                </p>
            @endif
            <p class="legal">© {{ date('Y') }} {{ $s['nombre'] }}. Todos los derechos reservados.</p>
        </div>
    </footer>
</body>
</html>