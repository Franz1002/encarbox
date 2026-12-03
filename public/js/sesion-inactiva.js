/*
 * La sesión se cierra a las 2 horas sin uso, salvo la de quien está en ruta (App\Services\SesionInactiva).
 *
 * "Uso" es tocar, escribir, hacer clic o mover la rueda (desplazar la página con el dedo, el teclado o la barra
 * también pasa por ahí). Lo que llega solo (el mapa que se actualiza, las conversaciones, la ubicación en vivo)
 * no cuenta; tampoco el evento "scroll", que también salta cuando la página se mueve sola. El último uso se
 * comparte entre las pestañas del mismo navegador (localStorage): usar una mantiene viva la sesión en todas.
 *
 * Dos minutos antes avisa arriba, con una cuenta regresiva y «Seguir» (desde el 3 de diciembre, a pedido de Franz):
 * así nadie pierde lo que estaba escribiendo. A quien está en ruta no se le avisa: no se le cierra.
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
    // Cuánto antes del cierre sale el aviso
    var AVISO_MS = 2 * 60000;
    var aviso = null;
    var reloj = null;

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

    function enRuta() {
        try {
            return !!(window.EncarboxUbicacion && window.EncarboxUbicacion.estaEnRuta && window.EncarboxUbicacion.estaEnRuta());
        } catch (e) { return false; }
    }

    // El aviso lleva sus propios estilos: no depende de que la página haya cargado otro CSS
    function estilos() {
        if (document.getElementById('eb-sesion-aviso-estilos')) return;
        var st = document.createElement('style');
        st.id = 'eb-sesion-aviso-estilos';
        st.textContent = '.eb-sesion-aviso{position:fixed;top:12px;left:50%;transform:translateX(-50%);z-index:60;'
            + 'display:flex;align-items:center;gap:12px;flex-wrap:wrap;justify-content:center;max-width:calc(100vw - 32px);'
            + 'box-sizing:border-box;padding:12px 16px;border-radius:12px;font-size:15px;line-height:1.35;'
            + 'background:rgb(var(--gray-900,17 24 39));color:#fff;box-shadow:0 10px 30px rgba(0,0,0,.35)}'
            + '@media (max-width:640px){.eb-sesion-aviso{left:16px;right:16px;transform:none;max-width:none}}'
            + '.dark .eb-sesion-aviso{background:rgb(var(--gray-100,243 244 246));color:rgb(var(--gray-950,3 7 18))}'
            + '.eb-sesion-aviso strong{font-variant-numeric:tabular-nums}'
            + '.eb-sesion-aviso button{font:inherit;font-weight:600;border:0;border-radius:8px;padding:8px 16px;cursor:pointer;'
            + 'background:rgb(var(--primary-600,22 163 74));color:#fff}';
        (document.head || document.documentElement).appendChild(st);
    }

    function quitarAviso() {
        if (reloj) { clearInterval(reloj); reloj = null; }
        if (aviso) { aviso.remove(); aviso = null; }
    }

    function mostrarAviso() {
        if (aviso || !document.body) return;
        estilos();

        aviso = document.createElement('div');
        aviso.className = 'eb-sesion-aviso';
        aviso.setAttribute('role', 'alert');

        var texto = document.createElement('span');
        var boton = document.createElement('button');
        boton.type = 'button';
        boton.textContent = 'Seguir';
        boton.addEventListener('click', function () {
            // Seguir es un uso, y se le cuenta al servidor ya, sin esperar el minuto
            enviado = 0;
            huboUso();
        });

        aviso.appendChild(texto);
        aviso.appendChild(boton);
        document.body.appendChild(aviso);

        function contar() {
            var queda = Math.max(0, cfg.minutos * 60000 - (Date.now() - ultimoUso()));
            // Usó el sistema en otra pestaña: el aviso ya no hace falta
            if (queda > AVISO_MS) { quitarAviso(); return; }
            var s = Math.ceil(queda / 1000);
            texto.textContent = '';
            texto.appendChild(document.createTextNode('Tu sesión se cerrará en '));
            var t = document.createElement('strong');
            t.textContent = Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
            texto.appendChild(t);
            texto.appendChild(document.createTextNode(' porque no se usó.'));
            if (queda <= 0) revisar();
        }

        contar();
        reloj = setInterval(contar, 1000);
    }

    function huboUso() {
        var ahora = Date.now();
        propio = ahora;
        quitarAviso();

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
        if (!cfg || cerrando) return;

        var sinUso = Date.now() - ultimoUso();

        if (sinUso < cfg.minutos * 60000) {
            // Faltan 2 minutos o menos: el aviso, salvo en ruta
            if (sinUso >= cfg.minutos * 60000 - AVISO_MS && !enRuta()) mostrarAviso();
            else quitarAviso();
            return;
        }

        cerrando = true;

        // Lo decide el servidor: a quien está en ruta no se le cierra
        avisar(cfg.inactiva).then(function (r) {
            if (r && r.seguir) {
                // En ruta: se vuelve a preguntar dentro de otras 2 horas
                quitarAviso();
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

                // Cada 10 segundos: el aviso sale a tiempo (sale a los 2 minutos del cierre)
                setInterval(revisar, 10000);
            } catch (e) { /* sin esto la sesión se cierra igual, desde el servidor, a las 2 horas y 2 minutos */ }
        },
    };
})();
