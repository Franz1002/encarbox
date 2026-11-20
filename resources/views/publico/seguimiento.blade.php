{{--
    Seguimiento del paquete, el formulario (SeguimientoController): número de paquete y últimos 4 dígitos del
    celular. Con el número en la dirección (el enlace de los mensajes) llega ya escrito y solo faltan los dígitos.
    No muestra nada de ningún paquete. Estilos en public/css/seguimiento.css.
--}}
@extends('publico.layout')

@section('titulo', 'Seguir mi paquete | Encarbox')
@section('descripcion', 'Vea dónde está su paquete de Encarbox con el número de paquete y los últimos 4 dígitos de su celular, sin cuenta ni contraseña.')

@php
    $s = config('encarbox.sitio');
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
@endphp

@push('cabeza')
    <link rel="stylesheet" href="{{ $v('css/seguimiento.css') }}">
@endpush

@push('guiones')
    <script src="{{ $v('js/seguimiento.js') }}" defer></script>
@endpush

@section('contenido')
<section class="cabeza seg-buscar">
    <div class="contenedor seg-buscar__fila">
        <div class="seg-buscar__texto">
            <h1>Siga su paquete</h1>
            <p>Con el número de paquete y los últimos 4 dígitos de su celular. Sin cuenta ni contraseña.</p>
        </div>

        <form class="seg-form" method="post" action="{{ route('seguimiento.consultar') }}" novalidate data-seg-form>
            @csrf

            <div @class(['seg-campo', 'seg-campo--error' => $errors->has('codigo')])>
                <label for="seg-codigo">Número de paquete</label>
                <input id="seg-codigo" class="seg-campo__codigo" name="codigo" type="text" value="{{ $codigo }}"
                       placeholder="ENB-K3A7UV" maxlength="12" autocomplete="off" autocapitalize="characters" spellcheck="false"
                       required aria-describedby="seg-codigo-ayuda{{ $errors->has('codigo') ? ' seg-codigo-error' : '' }}"
                       @if ($errors->has('codigo')) aria-invalid="true" @endif data-seg-codigo>
                <p class="seg-campo__ayuda" id="seg-codigo-ayuda">Está en el mensaje de WhatsApp y en el ticket del paquete.</p>
                @error('codigo')
                    <p class="seg-campo__error" id="seg-codigo-error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <div @class(['seg-campo', 'seg-campo--error' => $errors->has('digitos')])>
                <label for="seg-digitos">Últimos 4 dígitos de su celular</label>
                <input id="seg-digitos" class="seg-campo__digitos" name="digitos" type="text" inputmode="numeric"
                       pattern="[0-9]*" maxlength="4" placeholder="····" autocomplete="off" required
                       @if ($errors->has('digitos')) aria-invalid="true" aria-describedby="seg-digitos-error" @endif
                       @if ($codigo && ! $errors->has('codigo')) autofocus @endif data-seg-digitos>
                @error('digitos')
                    <p class="seg-campo__error" id="seg-digitos-error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <button class="boton seg-form__boton" type="submit">Ver mi paquete</button>
        </form>
    </div>
</section>

<section class="seccion">
    <div class="contenedor">
        <header class="seccion__titulo">
            <h2>¿Dónde está el número de paquete?</h2>
        </header>

        <div class="trio seg-ayuda">
            <article class="trio__item">
                @include('publico.parciales.icono', ['nombre' => 'mensaje'])
                <h3>En su WhatsApp</h3>
                <p>En el aviso que le llega cuando dejan un paquete para usted en Encarbox. Empieza con ENB-, como ENB-K3A7UV.</p>
            </article>
            <article class="trio__item">
                @include('publico.parciales.icono', ['nombre' => 'caja'])
                <h3>En el ticket</h3>
                <p>Va impreso en el ticket del paquete y en el comprobante de quien lo dejó.</p>
            </article>
            <article class="trio__item">
                @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                <h3>¿No lo encuentra?</h3>
                <p>Escríbanos por WhatsApp al
                    @foreach ($s['telefonos'] as $tel)<a class="enlace" href="https://wa.me/591{{ $tel }}" target="_blank" rel="noopener">{{ $tel }}</a>@if (! $loop->last) o al @endif @endforeach
                    y lo buscamos.</p>
            </article>
        </div>
    </div>
</section>
@endsection
