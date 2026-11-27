{{--
    La ventana de «Avisar al remitente» (App\Support\AccionAvisoPlazo), en Paquetes y en Vendedores: el mensaje de los
    30 días tal cual le va a llegar al vendedor, con todos sus paquetes que cumplieron el plazo (App\Services\PlazoCustodia),
    para leerlo antes de abrir WhatsApp. Los botones los pone la ventana. Estilos de «Escribirle», en public/css/paquetes.css.
--}}
<div class="eb-escribirle">
    @if ($cuantos === 0)
        {{-- Otra persona ya le avisó mientras esta ventana estaba abierta, o ya no esperan en la oficina --}}
        <p class="eb-escribirle__aviso eb-escribirle__aviso--listo">Ya se le avisó de todos sus paquetes con {{ $dias }} días. No hace falta escribirle otra vez.</p>
    @else
        @if ($sinWhatsapp)
            <p class="eb-escribirle__aviso">Su celular no sirve para abrir WhatsApp desde aquí. Revisa el número del remitente en el detalle del paquete.</p>
        @else
            <p class="eb-escribirle__nota">«Escribirle por WhatsApp» lo abre con este mensaje ya escrito. Envíalo y vuelve aquí a tocar «Ya le escribí»: {{ $cuantos === 1 ? 'el paquete queda anotado' : 'sus ' . $cuantos . ' paquetes quedan anotados' }} y {{ $diasAbandono }} días después se {{ $cuantos === 1 ? 'puede' : 'pueden' }} dar por {{ $cuantos === 1 ? 'abandonado' : 'abandonados' }}.</p>
        @endif

        <p class="eb-escribirle__mensaje eb-escribirle__mensaje--renglones">{{ $mensaje }}</p>
    @endif
</div>
