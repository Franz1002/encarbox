/*
 * El simulador de la página de una vendedora, para grabar videos (App\Services\SimuladorVendedora). La página es la de
 * verdad: aquí solo se cuida que un toque de más no saque de ella ni mande nada. Los celulares son inventados, pero
 * podrían ser de alguien: ningún WhatsApp se abre. Va antes que los demás guiones y escucha primero.
 */
(function () {
    'use strict';

    var base = document.currentScript.getAttribute('data-base');

    function parar(e) {
        e.preventDefault();
        e.stopImmediatePropagation();
    }

    window.addEventListener('click', function (e) {
        var enlace = e.target.closest ? e.target.closest('a[href]') : null;

        if (!enlace) return;

        var va = new URL(enlace.href, window.location.href);
        // Las pestañas y el detalle de un paquete sí; el reporte, para descargar, no
        if (va.origin !== window.location.origin || va.pathname.indexOf(base) !== 0 || va.pathname.indexOf('/reporte/') !== -1) parar(e);
    }, true);

    window.addEventListener('submit', parar, true);

    // Que la pantalla no se apague entre toma y toma
    function despierta() {
        if (navigator.wakeLock && !document.hidden) navigator.wakeLock.request('screen').catch(function () {});
    }

    despierta();
    document.addEventListener('visibilitychange', despierta);
})();
