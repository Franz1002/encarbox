/*
 * La app en el celular: el aviso para instalarla.
 * La barra de abajo no necesita JavaScript propio: la arma el servidor (resources/views/pwa/barra.blade.php).
 */
window.instalarApp = function () {
    'use strict';

    var CLAVE = 'encarbox-instalar-despues';
    var DIAS_SIN_INSISTIR = 30;

    // Abierta desde su ícono, ya instalada
    function instalada() {
        return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
    }

    // Quien tocó "Ahora no" no vuelve a ver el aviso por un mes
    function pospuesto() {
        try {
            var cuando = parseInt(localStorage.getItem(CLAVE), 10);
            return !!cuando && Date.now() - cuando < DIAS_SIN_INSISTIR * 24 * 60 * 60 * 1000;
        } catch (e) {
            return false;
        }
    }

    // En iPhone y iPad el navegador no ofrece instalar: se hace a mano desde "Compartir"
    var esIos = /iphone|ipad|ipod/i.test(navigator.userAgent)
        || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

    return {
        visible: false,
        // "boton": el navegador deja instalar con un toque. "pasos": hay que explicar dónde está la opción.
        modo: '',

        init() {
            var self = this;

            if (window.ebInstalar) this.mostrar('boton');
            window.addEventListener('eb-instalable', function () { self.mostrar('boton'); });
            window.addEventListener('appinstalled', function () { self.visible = false; });

            if (esIos) this.mostrar('pasos');
        },

        mostrar(modo) {
            if (instalada() || pospuesto()) return;

            this.modo = modo;
            this.visible = true;
        },

        async instalar() {
            var pedido = window.ebInstalar;
            if (!pedido) return;

            // El navegador deja usar cada aviso una sola vez
            window.ebInstalar = null;
            this.visible = false;

            try {
                pedido.prompt();
                var respuesta = await pedido.userChoice;
                if (respuesta && respuesta.outcome !== 'accepted') this.recordarDespues();
            } catch (e) { /* el navegador no mostró su ventana: no pasa nada */ }
        },

        despues() {
            this.visible = false;
            this.recordarDespues();
        },

        recordarDespues() {
            try { localStorage.setItem(CLAVE, String(Date.now())); } catch (e) { /* sin permiso para guardar */ }
        },
    };
};
