{{-- Una etiqueta en blanco para que el vendedor la llene con lapicero y la pegue en su paquete (27 de noviembre, a
     pedido de Franz, que eligió este diseño: como la etiqueta de las cajas de la oficina). La marca, la dirección del
     sitio (ahí el destinatario sigue su paquete) y, debajo, para quién es, su celular y qué es. $icono: el cubo en su
     cuadrito (en el PDF, la ruta del archivo; en la vista previa, su dirección). Sus estilos:
     parciales/etiqueta-vendedor-estilo.blade.php --}}
<div class="etv">
    <div class="etv__borde"></div>
    @if ($icono)
        <img class="etv__icono" src="{{ $icono }}" alt="">
    @endif
    <div class="etv__marca">ENCARBOX</div>
    <div class="etv__web">encarbox.org</div>
    <div class="etv__titulo">PAQUETE PARA ENTREGAR</div>

    <div class="etv__dato etv__d1"><span>&#9679;</span> Para</div>
    <div class="etv__linea etv__l1"></div>
    <div class="etv__dato etv__d2"><span>&#9679;</span> Celular</div>
    <div class="etv__linea etv__l2"></div>
    <div class="etv__dato etv__d3"><span>&#9679;</span> Qué es</div>
    <div class="etv__linea etv__l3"></div>
</div>
