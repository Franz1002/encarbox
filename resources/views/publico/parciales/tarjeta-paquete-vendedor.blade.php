{{-- Un paquete en la página de su vendedora: en «Mis paquetes» y en los resultados del buscador. $avisos: PaqueteDelVendedor::avisos --}}
@use('App\Services\EnlaceVendedor')
@use('App\Services\PaqueteDelVendedor')
@php
    [$estado, $detalle, $tono] = EnlaceVendedor::estado($paquete);
    $icono = ['oficina' => 'caja', 'camino' => 'camion', 'entregado' => 'visto'][$tono] ?? null;
@endphp
<li class="ven-paquete ven-paquete--{{ $tono }}" data-filtro="{{ PaqueteDelVendedor::filtro($paquete) }}" data-texto="{{ PaqueteDelVendedor::textoDeLaLista($paquete) }}" @if (PaqueteDelVendedor::porAtender($paquete, $avisos[$paquete->getKey()] ?? null)) data-atender @endif>
    <div class="ven-paquete__quien">
        {{-- Toda la tarjeta se toca: abre su detalle (public/js/vendedor-paquete.js) --}}
        <a class="ven-paquete__nombre ven-paquete__abrir" href="{{ route('vendedor.paquete', [$vendedor->enlace, $paquete->codigo]) }}" data-abrir-paquete>{{ $paquete->destinatario_nombre }}</a>
        <span class="ven-paquete__codigo">{{ $paquete->codigo }}</span>
    </div>
    {{-- En los resultados de una búsqueda, también qué es: puede ser lo que buscó --}}
    @if (($conQueEs ?? false) && filled($paquete->descripcion))
        <p class="ven-paquete__que">{{ $paquete->descripcion }}</p>
    @endif
    <div class="ven-paquete__estado">
        <span class="ven-estado ven-estado--{{ $tono }}">
            @if ($icono)
                @include('publico.parciales.icono', ['nombre' => $icono])
            @else
                <span class="ven-estado__signo" aria-hidden="true">!</span>
            @endif
            {{ $estado }}
        </span>
        <span class="ven-paquete__detalle">{{ $detalle }}</span>
        @if (PaqueteDelVendedor::faltaAvisarle($paquete, $avisos[$paquete->getKey()] ?? null))
            <strong class="ven-paquete__detalle ven-paquete__sin-aviso">No le llegó nuestro aviso: avísele usted.</strong>
        @endif
    </div>
    <p class="ven-paquete__fecha">Recibido el {{ EnlaceVendedor::fecha($paquete->created_at) }}</p>
</li>
