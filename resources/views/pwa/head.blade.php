{{-- Para instalar el sistema como app (PWA). PwaServiceProvider lo agrega al <head> del panel. --}}
<link rel="manifest" href="/manifest.json">
<meta name="theme-color" content="#001147">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Encarbox">
<link rel="apple-touch-icon" href="/img/pwa/apple-touch-icon.png">
<script>
    // El service worker solo se activa con HTTPS (o en localhost)
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register('/sw.js', { scope: '/admin/' }).catch(function () {});
        });
    }
</script>