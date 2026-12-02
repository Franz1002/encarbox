{{-- Registrar con la cámara del celular, en la PC: arriba de la lista de paquetes mientras hay un celular conectado
     (CreatePackage::$capturaToken). Pregunta cada 2 segundos cómo va (public/js/registro-camara.js, ebCapturaPc) y,
     cuando hay fotos nuevas o una deshecha, le pide a la página que las traiga (traerCapturas). wire:ignore: Livewire no
     la vuelve a dibujar, así no se pierde lo que muestra entre pregunta y pregunta. --}}
<div wire:ignore wire:key="captura-barra-{{ $token }}" class="eb-captura-barra" x-data="ebCapturaPc(@js(['url' => $url]))" data-estado="esperando" x-bind:data-estado="estado">
    <span class="eb-captura-barra__punto" aria-hidden="true"></span>
    <span class="eb-captura-barra__texto" x-text="texto" aria-live="polite">Esperando el celular: escanea el QR con su cámara.</span>
    <span class="eb-captura-barra__botones">
        <button type="button" class="eb-captura-barra__boton" x-on:click="$wire.mountAction('capturarConCelular')">Ver el QR</button>
        <button type="button" class="eb-captura-barra__boton" x-on:click="terminar()">Terminar</button>
    </span>
</div>
