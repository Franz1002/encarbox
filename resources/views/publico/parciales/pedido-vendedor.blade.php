{{--
    Un pedido por traer en la página del vendedor (App\Services\PedidosVendedor::paraLaPagina). Lo dibuja el servidor al
    abrir la página y, vacío dentro de un <template>, public/js/pedidos-vendedor.js para los que se agregan después: los
    datos los pone con textContent, nunca como HTML. Sin JavaScript, «Quitar» igual funciona (un formulario).
--}}
@php($pedido ??= null)

<li class="ven-ped" data-pedido="{{ $pedido['id'] ?? '' }}">
    <div class="ven-ped__datos">
        <span class="ven-ped__nombre" data-campo="nombre">{{ $pedido['nombre'] ?? '' }}</span>
        <span class="ven-ped__celular" data-campo="celular">{{ $pedido['celular'] ?? '' }}</span>
        <span class="ven-ped__que" data-campo="que_es">{{ $pedido['que_es'] ?? '' }}</span>
    </div>
    <div class="ven-ped__acciones">
        <button type="button" class="ven-ped__boton solo-js" data-corregir>Corregir</button>
        <form method="post" action="{{ $pedido ? route('vendedor.pedidos.quitar', ['enlace' => $enlace, 'pedido' => $pedido['id']]) : '' }}" data-quitar>
            @csrf
            @method('DELETE')
            <button type="submit" class="ven-ped__boton ven-ped__boton--quitar">Quitar</button>
        </form>
    </div>
</li>
