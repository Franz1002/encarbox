{{--
    La ventana de «Avisar a la vendedora» en la lista de paquetes (PackageResource::accionAvisarVendedora): el mensaje
    para la vendedora de una devolución (App\Services\DevolucionesVendedora), ya escrito y para cambiarlo si hace falta.
    «Escribirle por WhatsApp» abre el WhatsApp de la oficina con lo que diga el cuadro en ese momento (gratis: es wa.me).
    «Ya le avisé» lo anota, abajo. Estilos en public/css/paquetes.css.
--}}
<div class="eb-escribirle" x-data="{ texto: @js($mensaje), numero: @js($numero) }">
    @if ($avisado)
        <p class="eb-escribirle__aviso eb-escribirle__aviso--listo">{{ $avisado }}. Si hace falta, puedes escribirle otra vez.</p>
    @endif

    @if ($numero === null)
        <p class="eb-escribirle__aviso">Su celular no sirve para abrir WhatsApp desde aquí. Revisa el número en el detalle del paquete.</p>
    @else
        <p class="eb-escribirle__nota">Cambia el mensaje si quieres y toca «Escribirle por WhatsApp». Al volver, «Ya le avisé».</p>

        <textarea class="eb-avisar-vendedora__texto" rows="6" maxlength="{{ $largo }}" x-model="texto" aria-label="Mensaje para la vendedora"></textarea>

        <a class="eb-avisar-vendedora__boton" target="_blank" rel="noopener"
            x-bind:href="'https://wa.me/' + numero + '?text=' + encodeURIComponent(texto)"
            x-bind:target="'_blank'">
            Escribirle por WhatsApp
        </a>
    @endif
</div>
