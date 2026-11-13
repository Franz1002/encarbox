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
<script>
    // En el celular el menú lateral arranca cerrado: para moverse está la barra de abajo.
    // (El panel recuerda si quedó abierto; sin esto, la primera vez tapa toda la pantalla.)
    try {
        if (window.matchMedia('(max-width: 1023px)').matches) localStorage.setItem('isOpen', 'false');
    } catch (e) { /* sin permiso para guardar: el panel sigue igual que antes */ }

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
