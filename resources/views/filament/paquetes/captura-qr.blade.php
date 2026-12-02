{{-- «Capturar con el celular», en Registrar paquete (CreatePackage::datosDelQr): el QR que abre la cámara en el celular,
     conectada a este registro, y cómo seguir. «Celular conectado» lo dice la barra de arriba de la lista
     (captura-barra.blade.php), que avisa cada vez que pregunta (el evento eb-captura-estado). --}}
<div class="eb-captura-qr" x-data="{ conectado: false }" x-on:eb-captura-estado.window="conectado = !! ($event.detail && $event.detail.celular)">
    @if ($qr)
        <div class="eb-captura-qr__codigo" role="img" aria-label="Código QR para abrir la cámara en el celular">{!! $qr !!}</div>
    @endif

    <ol class="eb-captura-qr__pasos">
        <li>Abre la cámara del celular, apunta a este código y toca el enlace que aparece.</li>
        <li>Si te lo pide, entra con tu cuenta o con la de un compañero que registra.</li>
        <li>Fotografía cada etiqueta, una por una: el paquete aparece en esta lista, con «Varios» en qué es. Revisa el nombre y el celular al lado de su foto.</li>
    </ol>

    <p class="eb-captura-qr__conectado" x-show="conectado" x-cloak>✓ El celular está conectado. Ya puedes cerrar esta ventana.</p>

    @unless ($lee)
        <p class="eb-captura-qr__nota">La lectura automática todavía no está activada: las fotos llegan igual y los datos se escriben mirándolas.</p>
    @endunless

    @if ($url)
        <p class="eb-captura-qr__aqui"><a href="{{ $url }}" target="_blank" rel="noopener">¿Estás en el celular? Abre la cámara aquí</a></p>
    @endif
</div>
