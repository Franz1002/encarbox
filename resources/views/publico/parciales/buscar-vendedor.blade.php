{{-- Los resultados del buscador de la página del vendedor (VendedorController::buscar) --}}
@use('App\Services\PaqueteDelVendedor')
@if ($total === 0)
    <p class="ven-sin-resultados" role="status">Ningún paquete coincide con «{{ $texto }}». Pruebe con el nombre, el número, el celular o qué es.</p>
@else
    <p class="ven-grupo__titulo" role="status">{{ $total === 1 ? '1 paquete encontrado' : $total . ' paquetes encontrados' }}</p>
    <ol class="ven-lista">
        @foreach ($paquetes as $paquete)
            @include('publico.parciales.tarjeta-paquete-vendedor', ['conQueEs' => true])
        @endforeach
    </ol>
    @if ($total > $paquetes->count())
        <p class="ven-nota">Se muestran los {{ PaqueteDelVendedor::MAXIMO_BUSQUEDA }} más nuevos. Escriba algo más para encontrar el que busca.</p>
    @endif
@endif
