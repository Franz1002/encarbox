{{-- El detalle de un paquete en su propia página: sin JavaScript, o si la ventana no pudo cargarlo (VendedorController::paquete) --}}
@extends('publico.layout')

@php $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo)); @endphp

@section('titulo', 'Paquete ' . $paquete->codigo . ' | Encarbox')
@section('descripcion', 'Cómo va un paquete que un vendedor dejó en Encarbox.')
@section('privada', '1')
@section('whatsapp_texto', 'Hola, soy ' . $vendedor->nombre . '. Consulto por mis paquetes.')

@push('cabeza')
    <meta name="robots" content="noindex, nofollow">
    <link rel="stylesheet" href="{{ $v('css/vendedor.css') }}">
@endpush

@push('guiones')
    <script src="{{ $v('js/vendedor-paquete.js') }}" defer></script>
@endpush

@section('contenido')
    <section class="seccion ven-cuerpo">
        <div class="contenedor ven-detalle-pagina">
            <p><a href="{{ route('vendedor', $vendedor->enlace) }}#paquetes">Volver a mis paquetes</a></p>
            @include('publico.parciales.paquete-vendedor')
        </div>
    </section>
@endsection
