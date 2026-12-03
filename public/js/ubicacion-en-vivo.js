/*
 * La ubicación en vivo desde cualquier pantalla de la app (mira App\Services\UbicacionEnVivo).
 *
 * Mientras la persona tiene paquetes en ruta, su celular manda dónde está, en la pantalla que sea:
 * Mi ruta, Entregar paquete, Paquetes… La manda cada 20 segundos, o antes si se movió 50 metros
 * (pero no más de una vez cada 10 segundos), a la ruta privada /admin/ubicacion.
 * Solo desde un celular: una computadora daría una ubicación aproximada, la de su conexión.
 *
 * El navegador da la ubicación solo con la app abierta en la pantalla y con el permiso concedido.
 * El permiso se pide en Mi ruta (con un botón o al salir a ruta); en las demás pantallas, si ya está
 * dado, empieza sola. La página la arranca con EncarboxUbicacion.iniciar() (PwaServiceProvider).
 *
 * También da la ubicación para guardar dónde se entregó un domicilio (lugarDeEntrega, en Entregar
 * paquete) y, si la persona lo pide en Mi ruta, mantiene la pantalla encendida mientras dura la ruta.
 */
(function () {
    'use strict';

    var CLAVE_PANTALLA = 'encarbox-pantalla-encendida';

    var cfg = { enRuta: false, url: null, miRuta: null, cada: 20, metros: 50 };
    var iniciado = false;
    var enRuta = false;
    // apagada, revisando, pedir (falta el permiso), buscando, activa, sin_senal, bloqueada o no_soportada
    var estado = 'apagada';
    var vigia = null;        // el seguimiento del GPS (watchPosition)
    var latido = null;       // el reloj que la manda aunque el celular no avise nada nuevo
    var ultimaPos = null;    // la última que dio el celular: { lat, lng, acc, t }
    var ultimoEnvio = null;  // la última que se mandó: { lat, lng, t }
    var enviando = false;
    var pendiente = null;    // se movió apenas después de un envío: sale cuando se cumplan los 10 segundos
    var permiso = null;      // el permiso del navegador, para enterarse si lo cambian con la página abierta
    var bloqueo = null;      // la pantalla encendida (Wake Lock)
    var pidiendoPantalla = false;
    var oyentes = [];

    // Un celular o una tableta (el iPad nuevo se presenta como Mac, pero tiene pantalla táctil)
    var esCelular = /Android|iPhone|iPad|iPod|Mobi/i.test(navigator.userAgent)
        || (navigator.maxTouchPoints > 1 && /Macintosh/.test(navigator.userAgent));
    var puede = esCelular && 'geolocation' in navigator && window.isSecureContext;

    function info() {
        return {
            estado: estado,
            enRuta: enRuta,
            exactitud: ultimaPos ? Math.round(ultimaPos.acc) : null,
            posicion: ultimaPos ? { lat: ultimaPos.lat, lng: ultimaPos.lng, acc: ultimaPos.acc, t: ultimaPos.t } : null,
            pantalla: quierePantalla(),
            puedePantalla: esCelular && 'wakeLock' in navigator,
        };
    }

    function avisar() {
        marcarBarra();
        var datos = info();
        oyentes.slice().forEach(function (fn) {
            try { fn(datos); } catch (e) { /* un oyente con problemas no frena a los demás */ }
        });
    }

    function poner(nuevo) {
        estado = nuevo;
        avisar();
    }

    // En la barra de abajo, un punto verde en "Mi ruta" mientras se comparte: se ve desde cualquier pantalla
    function marcarBarra() {
        if (!cfg.miRuta) return;
        var enlace = document.querySelector('.eb-barra a[href="' + cfg.miRuta + '"]');
        if (!enlace) return;
        if (enlace.dataset.etiqueta === undefined) enlace.dataset.etiqueta = enlace.getAttribute('aria-label') || '';
        var activa = estado === 'activa';
        enlace.classList.toggle('eb-barra-vivo', activa);
        enlace.setAttribute('aria-label', enlace.dataset.etiqueta + (activa ? '. Compartiendo tu ubicación' : ''));
    }

    // Qué dice el navegador del permiso: 'granted', 'denied' o 'prompt' (todavía no se preguntó)
    function consultarPermiso() {
        if (!navigator.permissions || !navigator.permissions.query) return Promise.resolve('prompt');
        return navigator.permissions.query({ name: 'geolocation' }).then(function (p) {
            if (!permiso) {
                permiso = p;
                p.onchange = function () { alCambiarPermiso(p.state); };
            }
            return p.state;
        }, function () { return 'prompt'; });
    }

    // Empieza a compartir, pide el permiso o deja de compartir, según si hay algo en ruta
    function revisar() {
        if (!enRuta) {
            if (vigia !== null || estado !== 'apagada') detener();
            return;
        }
        if (vigia !== null || estado !== 'apagada') return;
        if (!puede) {
            // En la computadora no se comparte y no hace falta decirlo
            if (esCelular) poner('no_soportada');
            return;
        }

        poner('revisando');
        consultarPermiso().then(function (p) {
            if (!enRuta || vigia !== null || estado !== 'revisando') return;
            // Con el permiso ya dado, empieza sola; si falta, Mi ruta lo pide con un botón para que se entienda para qué es
            if (p === 'granted') compartir();
            else if (p === 'denied') poner('bloqueada');
            else poner('pedir');
        });
    }

    // El permiso cambió con la página abierta (por ejemplo, lo dio en los ajustes)
    function alCambiarPermiso(nuevo) {
        if (!enRuta) return;
        if (nuevo === 'granted') {
            if (vigia === null) compartir();
        } else if (nuevo === 'denied') {
            pararVigia();
            poner('bloqueada');
        } else if (vigia === null) {
            poner('pedir');
        }
    }

    // Empieza a seguir el GPS. Si falta el permiso, el navegador lo pregunta
    function compartir() {
        if (!enRuta || vigia !== null) return;
        if (!puede) {
            if (esCelular) poner('no_soportada');
            return;
        }

        poner('buscando');
        vigia = navigator.geolocation.watchPosition(nueva, fallo, { enableHighAccuracy: true, maximumAge: 10000, timeout: 30000 });
        clearInterval(latido);
        latido = setInterval(latir, cfg.cada * 1000);
        pedirPantalla();
    }

    function nueva(pos) {
        if (vigia === null) return; // llegó después de dejar de compartir
        var c = pos.coords;
        ultimaPos = { lat: c.latitude, lng: c.longitude, acc: c.accuracy, t: Date.now() };
        poner('activa');
        enviar();
    }

    function fallo(err) {
        if (vigia === null) return;
        if (err && err.code === 1) { // sin permiso
            pararVigia();
            poner('bloqueada');
            return;
        }
        // Sin señal o tardó demasiado: se sigue intentando. Si hay una reciente, se sigue usando esa
        if (!ultimaPos || Date.now() - ultimaPos.t > 60000) poner('sin_senal');
    }

    // Cada 20 segundos. Quieto, el celular puede pasar un rato sin avisar nada nuevo: se le pide la ubicación
    function latir() {
        if (vigia === null) return;
        if (!ultimaPos || Date.now() - ultimaPos.t > 60000) {
            navigator.geolocation.getCurrentPosition(nueva, function () { /* el aviso lo da el seguimiento */ },
                { enableHighAccuracy: true, maximumAge: 15000, timeout: 20000 });
            return;
        }
        enviar();
    }

    // Se manda cada 20 segundos, o antes si se movió 50 metros (pero no más de una vez cada 10 segundos)
    function enviar() {
        if (!ultimaPos || enviando || !cfg.url) return;

        var ahora = Date.now();
        if (ahora - ultimaPos.t > 120000) return; // ya no dice dónde está
        var desde = ultimoEnvio ? ahora - ultimoEnvio.t : Infinity;
        var movido = metros(ultimoEnvio, ultimaPos);
        if (desde < cfg.cada * 1000 - 1000) {
            if (movido < cfg.metros) return;
            if (desde < 10000) {
                if (pendiente === null) {
                    pendiente = setTimeout(function () { pendiente = null; enviar(); }, 10000 - desde + 50);
                }
                return;
            }
        }

        clearTimeout(pendiente);
        pendiente = null;
        var pos = ultimaPos;
        var token = document.querySelector('meta[name="csrf-token"]');
        enviando = true;

        fetch(cfg.url, {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true, // si se cambia de pantalla justo ahora, igual llega
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': token ? token.getAttribute('content') : '',
            },
            body: JSON.stringify({ lat: pos.lat, lng: pos.lng, exactitud: Math.round(pos.acc) }),
        })
            .then(function (r) {
                // Sin sesión (se cerró o venció): no tiene sentido seguir mandando
                if (r.status === 401 || r.status === 419) {
                    enRuta = false;
                    detener();
                    return null;
                }
                return r.ok ? r.json() : null;
            })
            .then(function (datos) {
                if (!datos) return;
                ultimoEnvio = { lat: pos.lat, lng: pos.lng, t: Date.now() };
                // Ya no le queda nada en ruta (entregó lo último, o se lo reasignaron)
                if (datos.seguir === false) {
                    enRuta = false;
                    detener();
                }
            })
            .catch(function () { /* sin conexión: se vuelve a intentar con la próxima */ })
            .then(function () { enviando = false; });
    }

    // Distancia en metros entre dos puntos { lat, lng } (sin el primero, infinita: hay que mandar)
    function metros(a, b) {
        if (!a) return Infinity;
        var r = Math.PI / 180;
        var dLat = (b.lat - a.lat) * r;
        var dLng = (b.lng - a.lng) * r;
        var h = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(a.lat * r) * Math.cos(b.lat * r) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
        return 2 * 6371008.8 * Math.asin(Math.min(1, Math.sqrt(h)));
    }

    function pararVigia() {
        if (vigia !== null && navigator.geolocation) navigator.geolocation.clearWatch(vigia);
        vigia = null;
        clearInterval(latido);
        latido = null;
        clearTimeout(pendiente);
        pendiente = null;
        ultimaPos = null;
        ultimoEnvio = null;
        soltarPantalla();
    }

    function detener() {
        pararVigia();
        poner('apagada');
    }

    // ---------- Pantalla encendida mientras dura la ruta ----------

    function quierePantalla() {
        try { return localStorage.getItem(CLAVE_PANTALLA) === '1'; } catch (e) { return false; }
    }

    function ponerPantalla(si) {
        try { localStorage.setItem(CLAVE_PANTALLA, si ? '1' : '0'); } catch (e) { /* sin permiso para guardar: vale solo mientras siga abierta */ }
        if (si) pedirPantalla();
        else soltarPantalla();
        avisar();
    }

    function pedirPantalla() {
        if (!('wakeLock' in navigator) || !esCelular || !quierePantalla() || vigia === null || document.hidden || bloqueo || pidiendoPantalla) return;
        pidiendoPantalla = true;
        navigator.wakeLock.request('screen')
            .then(function (b) {
                bloqueo = b;
                // El navegador la suelta solo al cambiar de app o con poca batería; al volver se pide de nuevo
                b.addEventListener('release', function () { if (bloqueo === b) bloqueo = null; });
            })
            .catch(function () { /* el navegador no lo permitió */ })
            .then(function () { pidiendoPantalla = false; });
    }

    function soltarPantalla() {
        if (!bloqueo) return;
        var b = bloqueo;
        bloqueo = null;
        b.release().catch(function () { /* ya estaba suelta */ });
    }

    // ---------- Para guardar dónde se entregó un domicilio ----------

    // Le pasa a fn cada ubicación nueva ({ estado: 'lista', pos }) o por qué no hay ({ estado }).
    // Si ya se está compartiendo usa la misma; si no, sigue el GPS solo mientras haga falta. Devuelve cómo parar.
    function seguirParaEntrega(fn) {
        if (!puede) {
            fn({ estado: esCelular ? 'no_soportada' : 'computadora' });
            return function () {};
        }
        if (vigia !== null) {
            return alCambiar(function (d) {
                if (d.posicion && Date.now() - d.posicion.t < 120000) fn({ estado: 'lista', pos: d.posicion });
                else if (d.estado === 'bloqueada' || d.estado === 'sin_senal') fn({ estado: d.estado });
            });
        }

        fn({ estado: 'buscando' });
        var id = navigator.geolocation.watchPosition(function (p) {
            fn({ estado: 'lista', pos: { lat: p.coords.latitude, lng: p.coords.longitude, acc: p.coords.accuracy, t: Date.now() } });
        }, function (err) {
            fn({ estado: err && err.code === 1 ? 'bloqueada' : 'sin_senal' });
        }, { enableHighAccuracy: true, maximumAge: 10000, timeout: 30000 });

        return function () { navigator.geolocation.clearWatch(id); };
    }

    // ---------- Lo que usan las páginas ----------

    function alCambiar(fn) {
        oyentes.push(fn);
        fn(info());
        return function () { oyentes = oyentes.filter(function (o) { return o !== fn; }); };
    }

    function iniciar(config) {
        if (iniciado) return;
        iniciado = true;
        Object.assign(cfg, config || {});
        enRuta = !!cfg.enRuta;

        document.addEventListener('visibilitychange', function () {
            if (document.hidden) return;
            // Al volver a la app: la pantalla encendida se pide de nuevo y, si la ubicación quedó vieja, se actualiza ya
            pedirPantalla();
            if (vigia !== null) latir();
        });

        revisar();
    }

    window.EncarboxUbicacion = {
        iniciar: iniciar,
        alCambiar: alCambiar,
        // Mi ruta la avisa en cada actualización: así se entera si salió a ruta o si ya terminó
        ponerEnRuta: function (si) {
            enRuta = !!si;
            revisar();
        },
        // ¿Está en ruta? El aviso de que la sesión se va a cerrar no sale en ruta: no se le cierra (sesion-inactiva.js)
        estaEnRuta: function () {
            return enRuta;
        },
        compartir: compartir,
        pantalla: ponerPantalla,
        seguirParaEntrega: seguirParaEntrega,
        esCelular: function () { return esCelular; },
    };

    /*
     * Entregar paquete, en un domicilio: mientras está abierta, va tomando la ubicación del celular para guardar
     * dónde se entregó. No le pide nada al servidor: los datos viajan con "Confirmar entrega".
     */
    window.lugarDeEntrega = function () {
        var parar = null;

        return {
            estado: 'buscando',
            exactitud: null,

            get texto() {
                switch (this.estado) {
                    case 'lista':
                        return this.exactitud > 100
                            ? 'Se guardará dónde lo entregas, aproximado (unos ' + this.exactitud + ' m).'
                            : 'Se guardará dónde lo entregas.';
                    case 'buscando': return 'Buscando tu ubicación para guardar dónde lo entregas…';
                    case 'bloqueada': return 'Tu ubicación está bloqueada: la entrega se guardará sin el lugar.';
                    case 'sin_senal': return 'No llega tu ubicación: la entrega se guardará sin el lugar.';
                    case 'no_soportada': return 'Este navegador no da la ubicación: la entrega se guardará sin el lugar.';
                    default: return ''; // en la computadora no se guarda el lugar: no hace falta decirlo
                }
            },

            init() {
                var self = this;
                if (!window.EncarboxUbicacion) {
                    this.estado = 'computadora';
                    return;
                }
                parar = window.EncarboxUbicacion.seguirParaEntrega(function (r) {
                    if (r.estado === 'lista') {
                        self.estado = 'lista';
                        self.exactitud = Math.round(r.pos.acc);
                        self.guardar(r.pos.lat, r.pos.lng, Math.round(r.pos.acc));
                    } else if (r.estado === 'bloqueada') {
                        self.estado = 'bloqueada';
                        self.guardar(null, null, null);
                    } else if (self.estado !== 'lista') {
                        self.estado = r.estado;
                    }
                });
            },

            // false: sin pedirle nada al servidor ahora, va con el próximo pedido (el de "Confirmar entrega")
            guardar(lat, lng, exactitud) {
                this.$wire.$set('entregaLat', lat, false);
                this.$wire.$set('entregaLng', lng, false);
                this.$wire.$set('entregaExactitud', exactitud, false);
            },

            destroy() {
                if (parar) parar();
            },
        };
    };
})();
