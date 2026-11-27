/*
 * Los avisos en el celular del vendedor (App\Services\Avisos\AvisosVendedor, 27 de noviembre, a pedido de Franz), en
 * su página (resources/views/publico/parciales/avisos-vendedor.blade.php):
 *
 * - La campanita de la cabecera abre una ventana donde los activa, elige cuáles quiere (cada casilla se guarda al
 *   tocarla) o los quita. Solo aparece si el navegador puede recibir avisos (en iPhone, para explicar que hay que
 *   instalar la página).
 * - El aviso de arriba, «¿Le avisamos en este celular?», solo en un celular, con la página abierta como app (o si ya
 *   dijo «Ahora no» a instalarla: así no salen los dos avisos a la vez), sin el permiso pedido todavía y sin «Ahora no»
 *   en los últimos 30 días.
 * - Al abrir la página, si tiene los avisos, se lo cuenta al servidor (que así sabe que siguen y trae lo que eligió);
 *   si la clave del sistema cambió, o si el navegador los perdió, los vuelve a pedir sin preguntar.
 *
 * El aviso en sí lo muestra el service worker de su página (public/sw-vendedor.js). Lo que no se pueda se calla: nunca
 * rompe la página.
 */
(function () {
    'use strict';

    var cfg = window.EncarboxAvisosVendedor;
    var boton = document.querySelector('[data-avisos-boton]');
    var ventana = document.querySelector('[data-avisos-ventana]');
    var oferta = document.querySelector('[data-avisos-oferta]');

    if (!cfg || !boton || !ventana) {
        return;
    }

    // '1': activó los avisos en este navegador (y no los quitó). Si el navegador los pierde, se piden solos
    var MARCA = 'encarbox-vendedor-avisos';
    // Hasta cuándo no se ofrece el aviso de arriba («Ahora no»)
    var PAUSA = 'encarbox-vendedor-avisos-pausa';
    var PAUSA_INSTALAR = 'encarbox-vendedor-instalar';
    var DIAS = 30;

    var agente = navigator.userAgent || '';
    var iphone = /iPhone|iPad|iPod/i.test(agente) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    var celular = iphone || /Android|Mobile/i.test(agente);
    var comoApp = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true;
    var equipo = celular ? 'este celular' : 'esta computadora';
    var trabajando = false;

    function leer(clave) {
        try { return window.localStorage.getItem(clave); } catch (e) { return null; }
    }

    function anotar(clave, valor) {
        try {
            if (valor === null) window.localStorage.removeItem(clave);
            else window.localStorage.setItem(clave, valor);
        } catch (e) { /* sin almacenamiento (navegación privada): se pone al día al abrir la página */ }
    }

    function soportado() {
        return window.isSecureContext && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    }

    // La promesa, o un error si tarda más de ms (por ejemplo, si el service worker no se pudo registrar)
    function conTiempo(promesa, ms) {
        return new Promise(function (bien, mal) {
            var reloj = setTimeout(function () { mal(new Error('tardó')); }, ms);
            promesa.then(function (v) { clearTimeout(reloj); bien(v); }, function (e) { clearTimeout(reloj); mal(e); });
        });
    }

    // El service worker de su página: lo registra también el guion de instalarla; registrarlo otra vez no hace nada
    function registro() {
        return conTiempo(
            navigator.serviceWorker.register(cfg.sw, { scope: cfg.alcance }).then(function () {
                return navigator.serviceWorker.ready;
            }),
            10000
        );
    }

    // La clave del sistema (base64url) en bytes, como la pide el navegador
    function bytes(b64) {
        var texto = String(b64).replace(/-/g, '+').replace(/_/g, '/');
        texto += '==='.slice((texto.length + 3) % 4);
        var crudo = atob(texto);
        var salida = new Uint8Array(crudo.length);
        for (var i = 0; i < crudo.length; i++) salida[i] = crudo.charCodeAt(i);
        return salida;
    }

    function mismaClave(buffer, clave) {
        if (!buffer || buffer.byteLength !== clave.length) return false;
        var a = new Uint8Array(buffer);
        for (var i = 0; i < clave.length; i++) {
            if (a[i] !== clave[i]) return false;
        }
        return true;
    }

    function enviar(url, datos) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': cfg.token || '',
            },
            body: JSON.stringify(datos),
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) {
                if (!r.ok) {
                    var error = new Error(j.message || 'Error ' + r.status);
                    error.estado = r.status;
                    error.mensaje = j.message || '';
                    throw error;
                }
                return j;
            });
        });
    }

    function suscribir(reg) {
        return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: bytes(cfg.clave) });
    }

    // La suscripción de este navegador con la clave de ahora (una con otra clave ya no sirve: se reemplaza)
    function suscripcion(reg, crear) {
        return reg.pushManager.getSubscription().then(function (s) {
            if (s && (!s.options || !s.options.applicationServerKey || mismaClave(s.options.applicationServerKey, bytes(cfg.clave)))) {
                return s;
            }
            if (!s && !crear) return null;
            return (s ? s.unsubscribe().catch(function () {}) : Promise.resolve()).then(function () { return suscribir(reg); });
        });
    }

    function datosDe(s, extra) {
        var datos = s.toJSON();
        Object.keys(extra || {}).forEach(function (clave) { datos[clave] = extra[clave]; });
        return datos;
    }

    /**
     * Cómo están los avisos aquí: "sin_soporte", "iphone" (falta instalar la página), "bloqueado" (negó el permiso),
     * "apagado" o "activado".
     */
    function estado() {
        if (iphone && !comoApp) return Promise.resolve('iphone');
        if (!soportado()) return Promise.resolve('sin_soporte');
        if (Notification.permission === 'denied') return Promise.resolve('bloqueado');
        if (Notification.permission !== 'granted') return Promise.resolve('apagado');

        return registro()
            .then(function (reg) { return reg.pushManager.getSubscription(); })
            .then(function (s) { return s ? 'activado' : 'apagado'; })
            .catch(function () { return 'sin_soporte'; });
    }

    /** Pide el permiso, activa los avisos en el navegador y se lo cuenta al servidor. Devuelve lo que eligió. */
    function activar() {
        return Promise.resolve(Notification.requestPermission())
            .then(function (permiso) {
                if (permiso !== 'granted') {
                    var error = new Error(permiso === 'denied' ? 'bloqueado' : 'sin_permiso');
                    error.codigo = error.message;
                    throw error;
                }
                return registro();
            })
            .then(function (reg) { return suscripcion(reg, true); })
            .then(function (s) { return enviar(cfg.guardar, datosDe(s, { activar: true })); })
            .then(function (respuesta) {
                anotar(MARCA, '1');
                return respuesta.tipos || [];
            });
    }

    /**
     * Al abrir la página: si tiene los avisos, se lo cuenta al servidor y trae lo que eligió. Si el navegador los perdió
     * (o cambió la clave del sistema), los vuelve a pedir: el permiso sigue dado, no pregunta nada.
     */
    function ponerAlDia() {
        if (!soportado() || Notification.permission !== 'granted' || (iphone && !comoApp)) return Promise.resolve(null);

        return registro()
            .then(function (reg) { return suscripcion(reg, leer(MARCA) === '1'); })
            .then(function (s) {
                if (!s) return null;
                return enviar(cfg.guardar, datosDe(s)).then(function (respuesta) {
                    anotar(MARCA, '1');
                    return respuesta.tipos || [];
                });
            })
            .catch(function () { return null; });
    }

    /** Guarda qué avisos quiere en este celular. */
    function elegir(tipos) {
        return registro()
            .then(function (reg) { return reg.pushManager.getSubscription(); })
            .then(function (s) {
                if (!s) throw new Error('sin_suscripcion');
                return enviar(cfg.guardar, datosDe(s, { tipos: tipos }));
            });
    }

    /** Quita los avisos de este celular, aquí y en el servidor. */
    function quitar() {
        anotar(MARCA, null);

        return registro()
            .then(function (reg) { return reg.pushManager.getSubscription(); })
            .then(function (s) {
                if (!s) return null;
                var endpoint = s.endpoint;
                return s.unsubscribe().catch(function () {}).then(function () {
                    return enviar(cfg.quitar, { endpoint: endpoint });
                });
            });
    }

    function textoDeError(error) {
        var codigo = error && (error.codigo || error.message);

        if (codigo === 'bloqueado') return 'Los avisos quedaron bloqueados. Mire aquí cómo permitirlos.';
        if (codigo === 'sin_permiso') return 'No dio el permiso. Vuelva a tocar «Activar avisos» y elija «Permitir».';
        if (codigo === 'sin_suscripcion') return 'Los avisos no están activados en ' + equipo + '. Actívelos de nuevo.';
        if (error && error.estado === 403 && error.mensaje) return error.mensaje;
        if (error && error.estado === 404) return 'Este enlace ya no funciona. Pídanos el suyo por WhatsApp.';
        if (error && error.estado === 419) return 'La página estuvo abierta mucho tiempo. Vuelva a cargarla y pruebe de nuevo.';
        if (error && error.estado === 429) return 'Fueron muchos intentos seguidos. Espere un minuto y vuelva a intentar.';
        if (error && error.estado) return 'No se pudo guardar. Vuelva a intentar.';
        if (error && error.name === 'TypeError') return 'Sin conexión. Vuelva a intentar cuando tenga internet.';
        return 'Este navegador no pudo activar los avisos. Abra su página en Chrome.';
    }

    // ── La ventana de la campanita ────────────────────────────────────────────────────────────────────

    var mensaje = ventana.querySelector('[data-avisos-mensaje]');
    var casillas = Array.prototype.slice.call(ventana.querySelectorAll('[data-avisos-tipo]'));
    var ninguno = ventana.querySelector('[data-avisos-ninguno]');

    ventana.querySelector('[data-avisos-titulo]').textContent = 'Avisos en ' + equipo;

    function decir(texto, error) {
        mensaje.textContent = texto || '';
        mensaje.classList.toggle('ven-avisos__mensaje--error', !!error);
    }

    function mostrar(e, tipos) {
        Array.prototype.forEach.call(ventana.querySelectorAll('[data-avisos-estado]'), function (parte) {
            parte.hidden = parte.getAttribute('data-avisos-estado') !== e;
        });

        if (tipos) {
            casillas.forEach(function (c) { c.checked = tipos.indexOf(c.value) !== -1; });
        }
        ninguno.hidden = !casillas.every(function (c) { return !c.checked; });

        // La campanita dice si están activados (con un punto verde) y cuántas casillas quedan marcadas no cambia eso
        boton.classList.toggle('cabecera__avisos--activo', e === 'activado');
        boton.setAttribute('aria-label', 'Avisos en ' + equipo + (e === 'activado' ? ': activados' : ''));
    }

    function revisar(tipos) {
        return estado().then(function (e) {
            mostrar(e, tipos);
            return e;
        });
    }

    function hacer(accion, listo) {
        if (trabajando) return Promise.resolve();
        trabajando = true;
        decir('');

        return Promise.resolve()
            .then(accion)
            .then(function (tipos) {
                decir(listo);
                return revisar(Array.isArray(tipos) ? tipos : null);
            })
            .catch(function (error) {
                decir(textoDeError(error), true);
                return revisar(null);
            })
            .then(function () { trabajando = false; });
    }

    function abrir() {
        decir('');
        mostrar('revisando');

        if (typeof ventana.showModal === 'function') {
            if (!ventana.open) ventana.showModal();
        } else {
            ventana.setAttribute('open', '');
        }

        // Al abrirla, lo que eligió viene del servidor (en otro celular pudo cambiar, o el servidor lo perdió)
        ponerAlDia().then(function (tipos) { return revisar(tipos); });
    }

    function cerrar() {
        if (typeof ventana.close === 'function' && ventana.open) ventana.close();
        else ventana.removeAttribute('open');
        boton.focus();
    }

    boton.addEventListener('click', abrir);
    ventana.querySelector('[data-avisos-cerrar]').addEventListener('click', cerrar);

    // Tocar afuera de la ventana (en el fondo oscuro) la cierra
    ventana.addEventListener('click', function (evento) {
        if (evento.target === ventana) cerrar();
    });

    ventana.querySelector('[data-avisos-activar]').addEventListener('click', function () {
        hacer(activar, 'Listo: le llegará un aviso de prueba en unos segundos. Elija aquí cuáles quiere.').then(esconderOferta);
    });

    ventana.querySelector('[data-avisos-quitar]').addEventListener('click', function () {
        hacer(quitar, 'Listo: ' + equipo + ' ya no recibe avisos.');
    });

    // Cada casilla se guarda al tocarla
    casillas.forEach(function (casilla) {
        casilla.addEventListener('change', function () {
            var tipos = casillas.filter(function (c) { return c.checked; }).map(function (c) { return c.value; });
            ninguno.hidden = tipos.length > 0;

            hacer(function () {
                return elegir(tipos).then(function (respuesta) { return respuesta.tipos || tipos; });
            }, 'Guardado.');
        });
    });

    // ── El aviso de arriba ────────────────────────────────────────────────────────────────────────────

    function enPausa(clave) {
        return Number(leer(clave) || 0) > Date.now();
    }

    function esconderOferta() {
        if (oferta) oferta.hidden = true;
    }

    function ofrecer() {
        if (!oferta || !celular || enPausa(PAUSA) || !soportado() || Notification.permission !== 'default') return;
        // En el navegador (sin instalar) sale el aviso de instalarla: este, recién si ya le dijo «Ahora no» a ese
        if (!comoApp && !enPausa(PAUSA_INSTALAR)) return;
        if (iphone && !comoApp) return;

        oferta.hidden = false;
    }

    if (oferta) {
        var si = oferta.querySelector('[data-avisos-oferta-si]');
        var no = oferta.querySelector('[data-avisos-oferta-no]');

        no.addEventListener('click', function () {
            anotar(PAUSA, String(Date.now() + DIAS * 24 * 60 * 60 * 1000));
            esconderOferta();
        });

        si.addEventListener('click', function () {
            if (trabajando) return;
            trabajando = true;
            si.disabled = true;

            activar()
                .then(function (tipos) {
                    oferta.querySelector('[data-avisos-oferta-titulo]').textContent = 'Listo: le avisaremos aquí';
                    oferta.querySelector('[data-avisos-oferta-texto]').textContent = 'Le llegará un aviso de prueba en unos segundos. Puede elegir cuáles quiere con la campanita de arriba.';
                    si.hidden = true;
                    no.textContent = 'Entendido';
                    no.addEventListener('click', esconderOferta);
                    mostrar('activado', tipos);
                })
                .catch(function (error) {
                    // Si negó el permiso, el aviso se va (sería insistir); si fue otra cosa, la campanita lo explica
                    esconderOferta();
                    if (error && error.codigo === 'bloqueado') anotar(PAUSA, String(Date.now() + DIAS * 24 * 60 * 60 * 1000));
                    if (!error || error.codigo !== 'sin_permiso') {
                        abrir();
                        decir(textoDeError(error), true);
                    }
                })
                .then(function () {
                    trabajando = false;
                    si.disabled = false;
                });
        });
    }

    // ── Al abrir la página ────────────────────────────────────────────────────────────────────────────

    estado().then(function (e) {
        // Un navegador que no puede recibir avisos no muestra la campanita
        if (e === 'sin_soporte') return;

        boton.hidden = false;
        mostrar(e);

        if (e === 'activado') {
            ponerAlDia().then(function (tipos) { if (tipos) mostrar('activado', tipos); });
        } else if (e === 'apagado') {
            ofrecer();
        }
    });
})();
