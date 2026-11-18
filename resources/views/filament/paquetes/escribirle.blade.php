{{--
    La ventana de "Escribirle" en la lista de paquetes (PackageResource::accionEscribirle): el mensaje de los
    7 días sin recoger tal cual le va a llegar al destinatario (App\Services\PaquetesSinRecoger), para leerlo
    antes de abrir WhatsApp. Los botones los pone la ventana. Estilos en public/css/paquetes.css.
--}}
<div class="eb-escribirle">
    @if ($escrito)
        {{-- Otra persona lo anotó mientras esta ventana estaba abierta, o la lista era de hace un rato --}}
        <p class="eb-escribirle__aviso eb-escribirle__aviso--listo">{{ $escrito }}. No hace falta escribirle otra vez.</p>
    @else
        @if ($deBaja)
            <p class="eb-escribirle__aviso">Pidió no recibir avisos por WhatsApp: si igual hace falta avisarle, mejor con una llamada.</p>
        @endif

        @if ($sinWhatsapp)
            <p class="eb-escribirle__aviso">Su celular no sirve para abrir WhatsApp desde aquí. Revisa el número en el detalle del paquete.</p>
        @else
            <p class="eb-escribirle__nota">«Escribirle por WhatsApp» lo abre con este mensaje ya escrito. Envíalo y vuelve aquí a tocar «Ya le escribí»: así deja de contarse.</p>
        @endif

        <p class="eb-escribirle__mensaje">{{ $mensaje }}</p>
    @endif
</div>
