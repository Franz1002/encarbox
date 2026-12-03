{{-- Para usar el sistema como app en el celular (PWA). PwaServiceProvider lo agrega al <head> del panel. --}}
@php
    // ?v= cambia cada vez que se modifica el archivo, así el celular no usa una copia vieja.
    // Esto va en todas las páginas del panel, también en la de inicio de sesión: si el archivo faltara, no tiene que tumbarlas
    $v = fn (string $archivo) => asset($archivo) . '?v=' . (@filemtime(public_path($archivo)) ?: 1);
@endphp
<link rel="manifest" href="/manifest.json">
<meta name="theme-color" content="#001147">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Encarbox">
<link rel="apple-touch-icon" href="/img/pwa/apple-touch-icon.png">
<link rel="stylesheet" href="{{ $v('css/app-movil.css') }}">
{{-- El aviso grande de arriba del panel (mensajes de WhatsApp que no llegaron) --}}
<link rel="stylesheet" href="{{ $v('css/avisos-panel.css') }}">
{{-- La lista de Paquetes: la ventana "Escribirle por WhatsApp" de los que llevan 7 días sin recoger --}}
<link rel="stylesheet" href="{{ $v('css/paquetes.css') }}">
{{-- Las fotos de las incidencias: en su detalle y en el del paquete --}}
<link rel="stylesheet" href="{{ $v('css/incidencias.css') }}">
{{-- El país al lado de cada campo de celular (App\Support\Telefono::conPais): el botón y la lista --}}
<link rel="stylesheet" href="{{ $v('css/celular-pais.css') }}">
<script src="{{ $v('js/celular-pais.js') }}" defer></script>
<script>
    // En el celular el menú lateral arranca cerrado: para moverse está la barra de abajo.
    // (El panel recuerda si quedó abierto; sin esto, la primera vez tapa toda la pantalla.)
    try {
        if (window.matchMedia('(max-width: 1023px)').matches) localStorage.setItem('isOpen', 'false');
    } catch (e) { /* sin permiso para guardar: el panel sigue igual que antes */ }

    // Le dice al sistema si esta pantalla es de celular, para que la lista de Paquetes llegue como tarjetas
    // y no como tabla (App\Support\Pantalla). Vale desde la página siguiente: esta ya llegó armada.
    // Si el celular se gira, la marca se corrige en el momento.
    try {
        var ebCelular = window.matchMedia('(max-width: {{ \App\Support\Pantalla::ANCHO_CELULAR }}px)');
        var ebMarcar = function () {
            document.cookie = '{{ \App\Support\Pantalla::MARCA }}=' + (ebCelular.matches ? '1' : '0')
                + '; path=/; max-age=31536000; samesite=lax';
        };
        ebMarcar();
        if (ebCelular.addEventListener) ebCelular.addEventListener('change', ebMarcar);
    } catch (e) { /* sin cookies: el sistema se guía por el tipo de navegador */ }

    // El navegador avisa cuando la app se puede instalar. Se guarda ese aviso para ofrecerla con un botón propio
    window.addEventListener('beforeinstallprompt', function (evento) {
        evento.preventDefault();
        window.ebInstalar = evento;
        window.dispatchEvent(new Event('eb-instalable'));
    });

    // El service worker solo se activa con HTTPS (o en localhost)
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register('/sw.js', { scope: '/admin/' }).catch(function () {});
        });
    }
</script>
<script src="{{ $v('js/app-movil.js') }}"></script>
{{-- Los efectos del panel (3 de diciembre): el check verde al entregar y registrar, los números que suben en los
     tableros y los toques en el celular. Sin movimiento si el celular pide reducirlo --}}
<link rel="stylesheet" href="{{ $v('css/efectos.css') }}">
<script src="{{ $v('js/efectos.js') }}" defer></script>
{{-- La ubicación en vivo de quien está en ruta, desde cualquier pantalla. La arranca PwaServiceProvider al final de la página --}}
<script src="{{ $v('js/ubicacion-en-vivo.js') }}"></script>
{{-- Cierra la sesión a las 2 horas sin uso, salvo en ruta (App\Services\SesionInactiva). También la arranca PwaServiceProvider --}}
<script src="{{ $v('js/sesion-inactiva.js') }}"></script>
{{-- Los avisos al celular de quienes cobran: activarlos en "Mi cuenta" y mantenerlos al día (App\Services\Avisos\AvisosCelular).
     También lo arranca PwaServiceProvider, solo para administradores y caja --}}
<script src="{{ $v('js/avisos-celular.js') }}"></script>
{{-- La campana de arriba en vivo: lo nuevo flotando, con sonido, y el número rojo (App\Services\Avisos\AvisosPanel).
     También la arranca PwaServiceProvider, solo para administradores y caja --}}
<link rel="stylesheet" href="{{ $v('css/campana.css') }}">
<script src="{{ $v('js/campana.js') }}"></script>
