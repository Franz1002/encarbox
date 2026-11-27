/*
 * La página del vendedor como una app en su celular (resources/views/publico/parciales/instalar-vendedor.blade.php, 27 de
 * noviembre, a pedido de Franz):
 *
 * - Registra el service worker (public/sw-vendedor.js, con el alcance /v/), que el navegador pide para instalarla.
 * - Muestra el aviso de arriba solo en un celular, sin la página ya abierta como app y si no tocó «Ahora no» en los
 *   últimos 30 días. En Android, recién cuando el navegador avisa que se puede instalar (beforeinstallprompt, que la
 *   página guarda en window.ebInstalarVendedor apenas llega): «Instalar» abre la ventana del navegador. En iPhone el
 *   navegador no ofrece instalar: el aviso explica el paso de Compartir.
 * - Le cuenta al sistema cuando la instala y cada vez que la abre desde el ícono (contar), para ver en Vendedores quién
 *   usa la app.
 */
(function () {
    'use strict';

    var aviso = document.querySelector('[data-instalar]');

    if (!aviso) {
        return;
    }

    // El service worker, solo con https (o en la propia computadora): sin él no se puede instalar
    if ('serviceWorker' in navigator && window.isSecureContext) {
        navigator.serviceWorker.register(aviso.getAttribute('data-sw'), { scope: aviso.getAttribute('data-alcance') })
            .catch(function () { /* sin service worker la página anda igual; solo no se instala */ });
    }

    var CLAVE = 'encarbox-vendedor-instalar';
    var DIAS = 30;
    var agente = navigator.userAgent || '';
    var iphone = /iPhone|iPad|iPod/i.test(agente) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    var celular = iphone || /Android|Mobile/i.test(agente);
    var comoApp = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true;

    /**
     * Le cuenta al sistema que la instaló o que la abrió desde el ícono (VendedorController::app), para ver en Vendedores
     * quién usa la app. Con sendBeacon, que llega aunque la página se cierre enseguida. Si falla, no pasa nada.
     */
    function contar(evento) {
        var url = aviso.getAttribute('data-app');

        if (!url || !window.FormData) {
            return;
        }

        try {
            var datos = new FormData();
            datos.append('_token', aviso.getAttribute('data-token') || '');
            datos.append('evento', evento);

            if (navigator.sendBeacon && navigator.sendBeacon(url, datos)) {
                return;
            }

            if (window.fetch) {
                fetch(url, { method: 'POST', body: datos, credentials: 'same-origin', keepalive: true }).catch(function () {});
            }
        } catch (e) {
            // Sin esto la página anda igual
        }
    }

    // La instaló: con el aviso de arriba o desde el menú del navegador
    window.addEventListener('appinstalled', function () {
        contar('instalada');
    });

    // Abierta desde el ícono, como app: lo cuenta y el aviso de instalar no hace falta
    if (comoApp) {
        contar('abierta');

        return;
    }

    if (!celular || enPausa()) {
        return;
    }

    var si = aviso.querySelector('[data-instalar-si]');
    var no = aviso.querySelector('[data-instalar-no]');

    function enPausa() {
        try {
            return Number(window.localStorage.getItem(CLAVE)) > Date.now();
        } catch (e) {
            return false;
        }
    }

    function pausar() {
        try {
            window.localStorage.setItem(CLAVE, String(Date.now() + DIAS * 24 * 60 * 60 * 1000));
        } catch (e) {
            // Sin almacenamiento (navegación privada): vuelve a aparecer la próxima vez
        }
    }

    no.addEventListener('click', function () {
        pausar();
        aviso.hidden = true;
    });

    // iPhone: el paso a mano, sin «Instalar»
    if (iphone) {
        aviso.querySelector('[data-instalar-android]').hidden = true;
        aviso.querySelector('[data-instalar-iphone]').hidden = false;
        si.hidden = true;
        no.textContent = 'Entendido';
        aviso.hidden = false;

        return;
    }

    // Android: recién cuando el navegador dice que se puede (si ya está instalada, no lo dice)
    function ofrecer() {
        if (window.ebInstalarVendedor) {
            si.disabled = false;
            aviso.hidden = false;
        }
    }

    si.addEventListener('click', function () {
        var pedido = window.ebInstalarVendedor;

        if (!pedido) {
            aviso.hidden = true;

            return;
        }

        // El aviso del navegador se usa una sola vez
        window.ebInstalarVendedor = null;
        si.disabled = true;
        pedido.prompt();

        Promise.resolve(pedido.userChoice).then(function (eleccion) {
            aviso.hidden = true;

            // Si dijo que no en la ventana del navegador, es como «Ahora no»
            if (!eleccion || eleccion.outcome !== 'accepted') {
                pausar();
            }
        }, function () {
            aviso.hidden = true;
        });
    });

    window.addEventListener('eb-instalable', ofrecer);
    window.addEventListener('appinstalled', function () {
        window.ebInstalarVendedor = null;
        aviso.hidden = true;
    });
    ofrecer();
})();
