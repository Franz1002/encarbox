{{-- Registrar en el celular (23 de diciembre, a pedido de Franz, 1A): desde el segundo paquete, el remitente en un renglón,
     con «Cambiar». Lee lo que hay escrito, sin ir al servidor. Lo que esconde lo esconde public/css/registro.css, solo en
     pantallas angostas y si nada del remitente tiene un error --}}
<div
    class="eb-r-resumen__fila"
    x-data="{
        abierto: false,
        get nombre() { return String($wire.$get('data.remitente_nombre') ?? '').trim() },
        get celular() { return String($wire.$get('data.remitente_telefono') ?? '').trim() },
        get varios() { return Object.keys($wire.$get('data.paquetes') ?? {}).length > 1 },
    }"
    x-on:registro-paquete-agregado.window="abierto = false"
    x-on:registro-pedidos-traidos.window="abierto = false"
    x-bind:data-cerrado="! abierto && varios && nombre !== '' && celular !== '' ? 'si' : 'no'"
>
    <span class="eb-r-resumen__quien">
        <span class="eb-r-resumen__que" x-text="$wire.$get('data.es_devolucion') ? 'Lo deja' : 'De'"></span>
        <strong x-text="nombre"></strong>
        <span x-text="celular"></span>
    </span>
    <button type="button" class="eb-r-resumen__cambiar" x-on:click="abierto = true">Cambiar</button>
</div>
