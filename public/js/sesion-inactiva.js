/*
 * La sesión se cierra a las 2 horas sin uso, salvo la de quien está en ruta (App\Services\SesionInactiva).
 *
 * "Uso" es tocar, escribir, hacer clic o mover la rueda (desplazar la página con el dedo, el teclado o la barra
 * también pasa por ahí). Lo que llega solo (el mapa que se actualiza, las conversaciones, la ubicación en vivo)
 * no cuenta; tampoco el evento "scroll", que también salta cuando la página se mueve sola. El último uso se
 * comparte entre las pestañas del mismo navegador (localStorage): usar una mantiene viva la sesión en todas.
 *
 * Se carga en el <head> de cada página del panel y la arranca PwaServiceProvider::sesion() al final de la
 * página, solo con la sesión iniciada. Si algo falla, no hace nada: nunca rompe la página.
 */
(function () {
    'use strict';

    var CLAVE = 'encarbox-ultimo-uso';
    var cfg = null;
    // Abrir la página también es uso
    var propio = Date.now();
    var guardado = 0;
    var enviado = 0;
    var cerrando = false;

    function leer() {
        try { return parseInt(localStorage.getItem(CLAVE) || '0', 10) || 0; } catch (e) { return 0; }
    }

    function guardar(cuando) {
        try { localStorage.setItem(CLAVE, String(cuando)); } catch (e) { /* sin permiso: vale el de esta pestaña */ }
    }

    function ultimoUso() {
        return Math.max(propio, leer());
    }

    function token() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function alInicio() {
        if (cfg) window.location.href = cfg.inicio;
    }

    // Al servidor: devuelve lo que responde, o null. Si la sesión ya se había cerrado, lleva al inicio
    function avisar(url) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': token(), 'Accept': 'application/json' },
        }).then(function (r) {
            if (r.redirected || r.status === 401 || r.status === 419) {
                alInicio();
                return null;
            }
            return r.ok ? r.json() : null;
        }).catch(function () { return null; });
    }

    function huboUso() {
        var ahora = Date.now();
        propio = ahora;

        // Sin escribir en cada movimiento: cada 5 segundos alcanza
        if (ahora - guardado > 5000) {
            guardado = ahora;
            guardar(ahora);
        }

        // Al servidor, como mucho una vez por minuto
        if (cfg && ahora - enviado > 60000) {
            enviado = ahora;
            avisar(cfg.uso);
        }
    }

    function revisar() {
        if (!cfg || cerrando || Date.now() - ultimoUso() < cfg.minutos * 60000) return;

        cerrando = true;

        // Lo decide el servidor: a quien está en ruta no se le cierra
        avisar(cfg.inactiva).then(function (r) {
            if (r && r.seguir) {
                // En ruta: se vuelve a preguntar dentro de otras 2 horas
                propio = Date.now();
                guardar(propio);
                cerrando = false;
                return;
            }

            if (r) alInicio();
            else cerrando = false; // sin respuesta (sin red): se vuelve a probar en la próxima revisión
        });
    }

    window.EncarboxSesion = {
        /**
         * ¿Alguien está mirando esta pestaña? A la vista y usada en los últimos $segundos (tocar, escribir, la rueda;
         * abrir la página también cuenta). Para Conversaciones: lo que llega a una pestaña escondida, o a una computadora
         * que quedó abierta sin nadie, no se da por leído.
         */
        mirando: function (segundos) {
            return !document.hidden && Date.now() - propio < segundos * 1000;
        },

        /**
         * Algo que hizo una persona en otro equipo y llega a esta página: las fotos que manda el celular a Registrar
         * paquete (public/js/registro-camara.js). Cuenta como uso, igual que tocar o escribir aquí.
         */
        uso: function () {
            huboUso();
        },

        iniciar: function (config) {
            if (cfg || !config) return;
            cfg = config;

            try {
                ['pointerdown', 'keydown', 'wheel', 'touchstart'].forEach(function (evento) {
                    document.addEventListener(evento, huboUso, { passive: true, capture: true });
                });

                // Al volver a la pestaña se revisa enseguida: el celular pudo estar una hora en el bolsillo
                document.addEventListener('visibilitychange', function () {
                    if (!document.hidden) revisar();
                });

                setInterval(revisar, 30000);
            } catch (e) { /* sin esto la sesión se cierra igual, desde el servidor, a las 2 horas y 2 minutos */ }
        },
    };
})();
