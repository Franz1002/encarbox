{{--
    Lo de adentro de «Resumen del mes» en Vendedores (VendedorResource::accionResumen): el mensaje del mes elegido
    tal cual le va a llegar (App\Services\ResumenDelMes::mensaje), para leerlo antes de abrir WhatsApp, y el botón
    que lo abre. Va aquí y no abajo con «Ya se lo envié»: así cambia con el mes. Usa el globo de chat de
    "Escribirle" (public/css/paquetes.css), con los renglones del mensaje.
--}}
<div class="eb-escribirle">
    @if ($mensaje === null)
        <p class="eb-escribirle__nota">En los últimos {{ \App\Services\ResumenDelMes::MESES }} meses no nos dejó paquetes: no hay resumen que enviarle.</p>
    @else
        @if ($enviado)
            <p class="eb-escribirle__aviso eb-escribirle__aviso--listo">El de {{ $mes }}: {{ $enviado }}. Si hace falta, se lo puedes enviar otra vez.</p>
        @endif

        @if ($sinWhatsapp)
            <p class="eb-escribirle__aviso">Su celular no sirve para abrir WhatsApp desde aquí: copia el mensaje y envíaselo como puedas.</p>
        @else
            <p class="eb-escribirle__nota">«Enviar por WhatsApp» lo abre con este mensaje ya escrito. Envíalo y vuelve aquí a tocar «Ya se lo envié».</p>
        @endif

        <p class="eb-escribirle__mensaje eb-escribirle__mensaje--renglones">{{ $mensaje }}</p>

        @if ($whatsapp)
            <div>
                <x-filament::button tag="a" :href="$whatsapp" target="_blank" rel="noopener" color="success" icon="heroicon-m-chat-bubble-left-right">
                    Enviar por WhatsApp
                </x-filament::button>
            </div>
        @endif
    @endif
</div>
