{{--
    La ventana de "Enviar enlace" en Vendedores (VendedorResource): el mensaje con su enlace privado, tal cual le
    va a llegar (App\Services\EnlaceVendedor::mensaje), para leerlo antes de abrir WhatsApp. Los botones los pone
    la ventana. Usa el globo de chat de "Escribirle" (public/css/paquetes.css).
--}}
<div class="eb-escribirle">
    @if ($enviado)
        <p class="eb-escribirle__aviso eb-escribirle__aviso--listo">{{ $enviado }}. Si lo perdió, se lo puedes enviar otra vez.</p>
    @endif

    @if ($sinWhatsapp)
        <p class="eb-escribirle__aviso">Su celular no sirve para abrir WhatsApp desde aquí: copia el enlace de su página y envíaselo como puedas.</p>
    @else
        <p class="eb-escribirle__nota">«Enviar por WhatsApp» lo abre con este mensaje ya escrito. Envíalo y vuelve aquí a tocar «Ya se lo envié».</p>
    @endif

    <p class="eb-escribirle__mensaje">{{ $mensaje }}</p>
</div>
