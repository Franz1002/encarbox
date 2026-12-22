{{-- encarbox.org/quillacollo (App\Services\ProximaSucursal): sin dirección ni fecha, que todavía no están --}}
@extends('publico.layout')

@section('titulo', 'Encarbox en ' . $sucursal->nombre . ', muy pronto | Encomiendas y entregas')
@section('descripcion', 'Muy pronto abrimos en ' . $sucursal->nombre . '. Si vendes por internet, déjanos tu celular y te avisamos: guardamos tus paquetes, avisamos a tus clientes y entregamos.')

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
    $anotada = session('espera_anotada');
    $errores = $errors->getBag('espera');
    $campo = fn (string $nombre) => $errores->has($nombre) ? 'sol-campo sol-campo--error' : 'sol-campo';
@endphp

<section class="cabeza">
    <div class="contenedor">
        <h1>Muy pronto en {{ $sucursal->nombre }} <span class="cabeza__sub">Encomiendas y entregas para tiendas en línea</span></h1>
        <p>Estamos preparando una nueva oficina. Si vendes por internet en {{ $sucursal->nombre }}, déjanos tu celular y te avisamos apenas abramos.</p>
    </div>
</section>

<section class="seccion sol" id="avisenme">
    <div class="contenedor sol__fila">
        <div class="sol__texto">
            <h2>Qué vas a tener cerca</h2>
            <ul class="lista">
                <li>Dejas tus paquetes y tus clientes los recogen cuando pueden.</li>
                <li>Les avisamos por WhatsApp, con su ticket.</li>
                <li>Ves en tu celular cuáles ya se entregaron.</li>
                <li>A ti no te cuesta nada: paga quien recibe.</li>
            </ul>
            <p class="sol__nota">¿Tienes pedidos ahora? Ya atendemos en Cochabamba. <a class="enlace" href="{{ route('vendedores') }}">Mira cómo trabajamos con vendedores</a>.</p>
        </div>

        @if ($anotada)
            <div class="sol-form sol-listo" role="status" tabindex="-1">
                @include('publico.parciales.icono', ['nombre' => 'mensaje'])
                <h3>¡Listo{{ $anotada['nombre'] ? ', ' . $anotada['nombre'] : '' }}!</h3>
                <p>Te escribiremos{{ $anotada['telefono'] ? ' al ' . $anotada['telefono'] : '' }} por WhatsApp apenas abramos en {{ $sucursal->nombre }}.</p>
            </div>
        @else
            <form class="sol-form" method="post" action="{{ route('quillacollo.anotar') }}" novalidate>
                @csrf

                @if ($errores->has('general'))
                    <p class="sol-form__error" role="alert">{{ $errores->first('general') }}</p>
                @endif

                <div class="{{ $campo('nombre') }}">
                    <label for="esp-nombre">Tu nombre</label>
                    <input id="esp-nombre" name="nombre" type="text" value="{{ old('nombre') }}" maxlength="120" autocomplete="name" required
                           @if ($errores->has('nombre')) aria-invalid="true" aria-describedby="esp-nombre-error" @endif>
                    @if ($errores->has('nombre'))<p class="sol-campo__error" id="esp-nombre-error">{{ $errores->first('nombre') }}</p>@endif
                </div>

                <div class="{{ $campo('tienda') }}">
                    <label for="esp-tienda">Tu tienda o página</label>
                    <input id="esp-tienda" name="tienda" type="text" value="{{ old('tienda') }}" maxlength="120" autocomplete="organization" required
                           @if ($errores->has('tienda')) aria-invalid="true" aria-describedby="esp-tienda-error" @endif>
                    @if ($errores->has('tienda'))<p class="sol-campo__error" id="esp-tienda-error">{{ $errores->first('tienda') }}</p>@endif
                </div>

                <div class="{{ $campo('telefono') }}">
                    <label for="esp-telefono">Tu celular de WhatsApp</label>
                    <span class="eb-celular" data-celular-grupo>
                        {!! \App\Support\Telefono::botonPais(old('telefono')) !!}
                        <input id="esp-telefono" name="telefono" type="tel" inputmode="tel" value="{{ old('telefono') }}" maxlength="30" placeholder="8 dígitos" autocomplete="tel" required data-celular
                               @if ($errores->has('telefono')) aria-invalid="true" aria-describedby="esp-telefono-error" @endif>
                    </span>
                    @if ($errores->has('telefono'))<p class="sol-campo__error" id="esp-telefono-error">{{ $errores->first('telefono') }}</p>@endif
                </div>

                {{-- Para robots: una persona no lo ve ni lo llena --}}
                <div class="sol-form__trampa" aria-hidden="true">
                    <label for="esp-sitio">No llenes este campo</label>
                    <input id="esp-sitio" name="sitio_web" type="text" tabindex="-1" autocomplete="off">
                </div>

                <div class="{{ $campo('acepto') }} sol-campo--casilla">
                    <label>
                        <input name="acepto" type="checkbox" value="1" @checked(old('acepto')) required
                               @if ($errores->has('acepto')) aria-invalid="true" aria-describedby="esp-acepto-error" @endif>
                        <span>Acepto que me escriban por WhatsApp y la <a class="enlace" href="{{ route('privacidad') }}" target="_blank">política de privacidad</a>.</span>
                    </label>
                    @if ($errores->has('acepto'))<p class="sol-campo__error" id="esp-acepto-error">{{ $errores->first('acepto') }}</p>@endif
                </div>

                <button class="boton sol-form__boton" type="submit">Quiero que me avisen</button>
            </form>
        @endif
    </div>
</section>
@endsection
