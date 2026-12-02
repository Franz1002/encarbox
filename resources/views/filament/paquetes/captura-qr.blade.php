{{-- «Capturar con celulares», en Registrar paquete (CreatePackage::datosDelQr): cómo entran los celulares a este
     registro. Con el QR, o desde «Ayudar a registrar» en el panel de cada celular (Registrar entre varios: varios a la
     vez). «Celular conectado» lo dice la barra de arriba de la lista (captura-barra.blade.php), que avisa cada vez que
     pregunta (el evento eb-captura-estado). --}}
<div class="eb-captura-qr" x-data="{ conectados: 0 }"
     x-on:eb-captura-estado.window="conectados = (($event.detail && $event.detail.celulares) || []).filter(c => c.conectado).length || (($event.detail && $event.detail.celular) ? 1 : 0)">
    @if ($qr)
        <div class="eb-captura-qr__codigo" role="img" aria-label="Código QR para abrir la cámara en el celular">{!! $qr !!}</div>
    @endif

    <ol class="eb-captura-qr__pasos">
        <li>En cada celular que ayuda, entra al sistema y toca <strong>«Ayudar a registrar»</strong> (en la barra de abajo, o en Paquetes). O apunta su cámara a este código.</li>
        <li>Cada uno manda los paquetes con una foto de la etiqueta o con <strong>«Escribir»</strong>, eligiendo el tamaño. Pueden ser 2, 3 o más celulares a la vez.</li>
        <li>Todo llega a esta lista, con «Varios» en qué es y quién lo mandó. Revisa y toca «Registrar»: un solo recibo para todos.</li>
    </ol>

    <p class="eb-captura-qr__conectado" x-show="conectados > 0" x-cloak
       x-text="conectados === 1 ? '✓ Un celular está conectado. Ya puedes cerrar esta ventana.' : '✓ ' + conectados + ' celulares están conectados. Ya puedes cerrar esta ventana.'"></p>

    @unless ($lee)
        <p class="eb-captura-qr__nota">La lectura automática todavía no está activada: las fotos llegan igual y los datos se escriben mirándolas.</p>
    @endunless

    @if ($url)
        <p class="eb-captura-qr__aqui"><a href="{{ $url }}" target="_blank" rel="noopener">¿Estás en el celular? Abre la cámara aquí</a></p>
    @endif
</div>
