/*
 * Los avisos al celular de quienes cobran (App\Services\Avisos\AvisosCelular): activarlos en este navegador desde
 * "Mi cuenta" y mantenerlos al día solos. Se carga en todas las páginas del panel (pwa/head.blade.php) y lo arranca
 * PwaServiceProvider al final de la página, solo para administradores y caja (window.EncarboxAvisos.iniciar).
 *
 * Lo que no se pueda (un navegador sin avisos, sin https, el iPhone sin la app instalada) se calla: nunca rompe la
 * página. El aviso en sí lo muestra el service worker (public/sw.js).
 */
(function () {
    'use strict';

    var cfg = null;
    // '1': alguien activó los avisos en este navegador (y no los desactivó). Si el navegador los pierde, se piden solos
    var MARCA = 'encarbox-avisos';
    // Cuándo se le contó al servidor por última vez que este navegador sigue con avisos (para hacerlo una vez por día)
    var AL_DIA = 'encarbox-avisos-al-dia';
    var UN_DIA = 24 * 60 * 60 * 1000;

    function leer(clave) {
        try { return localStorage.getItem(clave); } catch (e) { return null; }
    }

    function anotar(clave, valor) {
        try {
            if (valor === null) localStorage.removeItem(clave);
            else localStorage.setItem(clave, valor);
        } catch (e) { /* sin permiso para guardar: se pone al día en cada página */ }
    }

    function esIphone() {
        return /iPhone|iPad|iPod/.test(navigator.userAgent || '');
    }

    function instalada() {
        try {
            return window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
        } catch (e) {
            return false;
        }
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

    function registro() {
        return conTiempo(navigator.serviceWorker.ready, 10000);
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
        var token = document.querySelector('meta[name="csrf-token"]');

        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': token ? token.getAttribute('content') : '',
            },
            body: JSON.stringify(datos),
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) {
                if (!r.ok) {
                    var error = new Error(j.message || 'Error ' + r.status);
                    error.estado = r.status;
                    throw error;
                }
                return j;
            });
        });
    }

    function suscribir(reg) {
        return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: bytes(cfg.clave) });
    }

    function contarAlServidor(suscripcion) {
        return enviar(cfg.guardar, suscripcion.toJSON()).then(function () {
            anotar(MARCA, '1');
            anotar(AL_DIA, String(Date.now()));
            return suscripcion;
        });
    }

    /**
     * Cómo están los avisos en este navegador: "sin_https", "iphone" (falta instalar la app), "sin_soporte",
     * "bloqueado" (se negó el permiso), "apagado" o "activado".
     */
    function estado() {
        if (!window.isSecureContext) return Promise.resolve('sin_https');
        if (esIphone() && !instalada()) return Promise.resolve('iphone');
        if (!soportado()) return Promise.resolve('sin_soporte');
        if (Notification.permission === 'denied') return Promise.resolve('bloqueado');

        return registro()
            .then(function (reg) { return reg.pushManager.getSubscription(); })
            .then(function (s) { return s && Notification.permission === 'granted' ? 'activado' : 'apagado'; })
            .catch(function () { return 'sin_soporte'; });
    }

    /** Pide el permiso (si hace falta), activa los avisos en el navegador y se lo cuenta al servidor. */
    function activar() {
        if (!cfg) return Promise.reject(new Error('sin_config'));

        return Notification.requestPermission()
            .then(function (permiso) {
                if (permiso !== 'granted') {
                    var error = new Error(permiso === 'denied' ? 'bloqueado' : 'sin_permiso');
                    error.codigo = error.message;
                    throw error;
                }
                return registro();
            })
            .then(function (reg) {
                return reg.pushManager.getSubscription().then(function (s) {
                    if (s && mismaClave(s.options && s.options.applicationServerKey, bytes(cfg.clave))) return s;
                    // Una suscripción con otra clave (la del sistema cambió) ya no sirve: se reemplaza
                    return (s ? s.unsubscribe().catch(function () {}) : Promise.resolve()).then(function () { return suscribir(reg); });
                });
            })
            .then(contarAlServidor);
    }

    /** Quita los avisos de este navegador y se lo cuenta al servidor. */
    function desactivar() {
        anotar(MARCA, null);
        anotar(AL_DIA, null);

        return registro()
            .then(function (reg) { return reg.pushManager.getSubscription(); })
            .then(function (s) {
                if (!s) return null;
                var endpoint = s.endpoint;
                return s.unsubscribe().catch(function () {}).then(function () {
                    return cfg ? enviar(cfg.quitar, { endpoint: endpoint }) : null;
                });
            });
    }

    /** Apaga los avisos solo en este navegador (el sistema ya no lo tiene anotado). */
    function apagarAqui() {
        anotar(MARCA, null);
        anotar(AL_DIA, null);

        return registro()
            .then(function (reg) { return reg.pushManager.getSubscription(); })
            .then(function (s) { return s ? s.unsubscribe() : null; })
            .catch(function () { return null; });
    }

    /** Un aviso de prueba a este navegador, en el momento. */
    function probar() {
        if (!cfg) return Promise.reject(new Error('sin_config'));

        // Primero se anota a nombre de quien prueba (un celular prestado puede estar a nombre de otra persona)
        return ponerAlDia(true)
            .then(registro)
            .then(function (reg) { return reg.pushManager.getSubscription(); })
            .then(function (s) {
                if (!s) throw new Error('sin_suscripcion');
                return enviar(cfg.probar, { endpoint: s.endpoint });
            });
    }

    /**
     * Mantiene los avisos al día sin que nadie toque nada: una vez por día le cuenta al servidor que este navegador
     * sigue con avisos (y a nombre de quién está entrando); si la clave del sistema cambió, o si el navegador los
     * perdió después de activarlos aquí, los vuelve a pedir (el permiso sigue dado: no pregunta nada).
     * forzar: aunque ya se haya hecho hoy (al abrir "Mi cuenta").
     */
    function ponerAlDia(forzar) {
        var clave;

        return Promise.resolve()
            .then(function () {
                if (!cfg || !soportado() || Notification.permission !== 'granted') return null;
                clave = bytes(cfg.clave);
                return registro();
            })
            .then(function (reg) {
                if (!reg) return null;
                return reg.pushManager.getSubscription().then(function (s) {
                    if (!s) return leer(MARCA) === '1' ? suscribir(reg) : null;

                    if (s.options && s.options.applicationServerKey && !mismaClave(s.options.applicationServerKey, clave)) {
                        return s.unsubscribe().catch(function () {}).then(function () { return suscribir(reg); });
                    }

                    var ultima = Number(leer(AL_DIA) || 0);
                    return forzar || Date.now() - ultima > UN_DIA ? s : null;
                });
            })
            .then(function (s) { return s ? contarAlServidor(s) : null; })
            .catch(function () { return null; });
    }

    // La huella (sha256) de la dirección de este navegador, para marcarlo en la lista de "Mi cuenta"
    function huella() {
        if (!soportado() || !window.crypto || !crypto.subtle || !window.TextEncoder) return Promise.resolve('');

        return registro()
            .then(function (reg) { return reg.pushManager.getSubscription(); })
            .then(function (s) {
                if (!s) return '';
                return crypto.subtle.digest('SHA-256', new TextEncoder().encode(s.endpoint)).then(function (h) {
                    return Array.prototype.map.call(new Uint8Array(h), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
                });
            })
            .catch(function () { return ''; });
    }

    function textoDeError(error, equipo) {
        var codigo = error && (error.codigo || error.message);

        if (codigo === 'bloqueado') return 'Bloqueaste los avisos en este navegador. Mira abajo cómo permitirlos.';
        if (codigo === 'sin_permiso') return 'No diste el permiso. Vuelve a tocar «Activar» y elige «Permitir».';
        if (codigo === 'sin_suscripcion') return 'Los avisos no están activados en ' + equipo + '. Actívalos de nuevo.';
        if (error && error.estado === 403) return 'Tu cuenta no recibe estos avisos.';
        if (error && error.estado === 419) return 'Tu sesión se cerró. Vuelve a entrar y prueba de nuevo.';
        if (error && error.estado === 429) return 'Fueron muchos intentos seguidos. Espera un minuto y prueba de nuevo.';
        if (error && error.estado) return 'No se pudo guardar (error ' + error.estado + '). Prueba de nuevo.';
        if (error && error.name === 'TypeError') return 'Sin conexión. Prueba de nuevo cuando tengas internet.';
        return 'Este navegador no pudo activar los avisos. En el celular, usa Chrome.';
    }

    window.EncarboxAvisos = {
        iniciar: function (config) {
            cfg = config;
            // Se espera a que la página termine de cargar: así no compite con lo demás
            setTimeout(function () { ponerAlDia(false); }, 3000);
        },
        activo: function () { return cfg !== null; },
        estado: estado,
        activar: activar,
        desactivar: desactivar,
        probar: probar,
        ponerAlDia: ponerAlDia,
        huella: huella,
    };

    // La sección "Avisos en este celular" de "Mi cuenta" (resources/views/filament/cuenta/avisos.blade.php)
    document.addEventListener('alpine:init', function () {
        window.Alpine.data('ebAvisosCuenta', function (equipo) {
            return {
                equipo: equipo || 'este celular',
                estado: 'revisando',
                trabajando: false,
                mensaje: '',
                error: false,
                huella: '',

                init: function () {
                    this.revisar(true);
                },

                revisar: function (alEntrar) {
                    var self = this;
                    return estado().then(function (e) {
                        self.estado = e;
                        if (e !== 'activado') {
                            self.huella = '';
                            return null;
                        }
                        // Al abrir "Mi cuenta" se le cuenta al servidor en el momento: si lo había perdido, lo recupera
                        return (alEntrar ? ponerAlDia(true) : Promise.resolve())
                            .then(huella)
                            .then(function (h) { self.huella = h; });
                    });
                },

                hacer: function (accion, listo) {
                    var self = this;
                    if (self.trabajando) return;
                    self.trabajando = true;
                    self.mensaje = '';
                    self.error = false;

                    // Dentro de una promesa: un navegador viejo puede fallar antes de devolver la suya
                    Promise.resolve()
                        .then(accion)
                        .then(function (respuesta) {
                            if (respuesta && respuesta.ok === false) {
                                self.error = true;
                                self.mensaje = respuesta.error || 'No se pudo enviar.';
                                // El sistema ya no tiene este navegador: se apaga aquí también, para activarlo de nuevo
                                if (respuesta.quitado) return apagarAqui();
                            } else {
                                self.mensaje = listo;
                            }
                            return null;
                        })
                        .catch(function (e) {
                            self.error = true;
                            self.mensaje = textoDeError(e, self.equipo);
                        })
                        .then(function () { return self.revisar(false); })
                        .then(function () {
                            self.trabajando = false;
                            // La lista de equipos de abajo la arma el servidor
                            if (self.$wire) self.$wire.$refresh();
                        });
                },

                activar: function () {
                    this.hacer(activar, 'Listo: los avisos llegan a ' + this.equipo + '. Prueba con «Enviar un aviso de prueba».');
                },

                desactivar: function () {
                    this.hacer(desactivar, 'Listo: ' + this.equipo + ' ya no recibe avisos.');
                },

                probar: function () {
                    this.hacer(probar, 'Aviso enviado: tiene que aparecer en unos segundos. Si no aparece, revisa que Chrome tenga permiso para mostrar notificaciones en el celular.');
                },
            };
        });
    });
})();
