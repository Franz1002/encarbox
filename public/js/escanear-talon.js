/*
 * "Escanear" en Entregar paquete (App\Filament\Pages\EntregaPaquete): la cámara lee el QR del talón (el adhesivo
 * del paquete, "REF-0457") o el del ticket del destinatario ("ENB-K3A7UV") y abre ese paquete, como al escribirlo.
 *
 * Lo leído se le pasa al servidor (escaneado()), que dice si es de Encarbox (App\Support\CodigoEscaneado). Si lo es,
 * la ventana se cierra y la página muestra el paquete; si es otro QR (el enlace de un vendedor, cualquier otro), lo
 * avisa y la cámara sigue mirando. El celular del destinatario se sigue pidiendo para entregar.
 *
 * La lectura la hace qr-scanner (public/vendor/qr-scanner/, licencia MIT), que se carga recién al tocar "Escanear":
 * usa el lector de QR del navegador si lo trae (Chrome en Android) y, si no (iPhone, Chrome en Windows), uno propio
 * que corre aparte (un worker). Todo está en el sistema: no le pide nada a otro sitio.
 *
 * Un lector USB no pasa por aquí: escribe en el buscador como un teclado.
 */
(function () {
    'use strict';

    // Un QR que no es de Encarbox no se vuelve a mandar al servidor mientras siga a la vista: la cámara lo lee
    // varias veces por segundo
    var REPETIDO_MS = 3000;
    // El aviso de "ese QR no es de Encarbox" vuelve a ser la indicación de siempre pasado este rato
    var AVISO_MS = 4000;
    // Si el servidor no contesta en este rato, la cámara vuelve a mirar. Hace falta: si el pedido falla (sin red, un
    // error del servidor), Livewire nunca resuelve la promesa de $wire.escaneado()
    var ESPERA_MS = 10000;
    var LECTURAS_POR_SEGUNDO = 10;

    var APUNTA = 'Apunta al QR del talón (el adhesivo del paquete) o al del ticket del destinatario.';
    var BUSCANDO = 'Leído. Buscando el paquete…';
    var AJENO = 'Ese QR no es de un paquete de Encarbox. Apunta al del talón o al del ticket.';
    var SIN_RESPUESTA = 'No se pudo buscar el paquete. Revisa la conexión y vuelve a apuntar al QR.';

    var ERRORES = {
        inseguro: {
            titulo: 'Aquí la cámara no funciona',
            detalle: 'El navegador solo deja usar la cámara con https. Abre el sistema desde https://encarbox.org/admin, o escribe el número del paquete.',
        },
        sin_soporte: {
            titulo: 'Este navegador no deja usar la cámara',
            detalle: 'Prueba con Chrome o Safari actualizados, o escribe el número del paquete.',
        },
        bloqueada: {
            titulo: 'La cámara está bloqueada',
            detalle: 'Abre los permisos del navegador o de la app, elige Cámara → Permitir y toca "Volver a intentar".',
        },
        sin_camara: {
            titulo: 'No encontramos una cámara',
            detalle: 'Este equipo no tiene cámara, o está desconectada. Escribe el número del paquete o usa un lector de códigos.',
        },
        no_abre: {
            titulo: 'No se pudo abrir la cámara',
            detalle: 'Si el navegador te preguntó, elige Permitir. Si otra aplicación la está usando, ciérrala. Después toca "Volver a intentar".',
        },
        sin_biblioteca: {
            titulo: 'No se pudo cargar el lector de QR',
            detalle: 'Revisa la conexión a internet y toca "Volver a intentar".',
        },
    };

    // La biblioteca, una sola vez por página. Se pide con su dirección completa: así el lector propio (el worker) se
    // busca al lado de ella, en public/vendor/qr-scanner/, y no al lado de la página
    var modulo = null;

    function cargar(url) {
        if (!modulo) {
            modulo = import(url)
                .then(function (m) { return m.default; })
                .catch(function (e) {
                    modulo = null; // "Volver a intentar" la vuelve a pedir
                    throw { ebTipo: 'sin_biblioteca', causa: e };
                });
        }

        return modulo;
    }

    // El permiso de la cámara, si el navegador lo dice: 'granted', 'denied', 'prompt' o null
    function permisoCamara() {
        try {
            if (!navigator.permissions || !navigator.permissions.query) return Promise.resolve(null);
            return navigator.permissions.query({ name: 'camera' })
                .then(function (r) { return r.state; }, function () { return null; });
        } catch (e) {
            return Promise.resolve(null);
        }
    }

    // Si el equipo tiene alguna cámara. Ante la duda, sí: el aviso de "no se pudo abrir" sirve igual
    function hayCamara() {
        try {
            return navigator.mediaDevices.enumerateDevices()
                .then(function (lista) {
                    return lista.some(function (d) { return d.kind === 'videoinput'; });
                }, function () { return true; });
        } catch (e) {
            return Promise.resolve(true);
        }
    }

    function vibrar() {
        try {
            if (navigator.vibrate) navigator.vibrate(60);
        } catch (e) { /* sin vibración */ }
    }

    window.escanearTalon = function (cfg) {
        // Lo de la biblioteca va fuera de los datos de Alpine: así no lo envuelve en los suyos
        var lector = null;     // el QrScanner abierto
        var video = null;      // su <video>: uno nuevo cada vez que se abre
        var turno = 0;         // cambia al abrir y al cerrar: lo que llega tarde de una vez anterior se descarta
        var ultimo = { texto: null, t: 0 };
        var foco = null;       // dónde estaba el foco al abrir (el botón "Escanear"), para devolverlo al cerrar
        var relojAviso = null;
        var relojEspera = null;

        return {
            abierto: false,
            // cerrado, cargando, mirando, buscando o error
            estado: 'cerrado',
            aviso: '',
            ajeno: false,      // el aviso es de un QR que no sirve: va en rojo
            error: null,       // { titulo, detalle }: por qué no se puede usar la cámara
            linterna: null,    // null si la cámara no tiene; si tiene, si está encendida
            camaras: [],

            abrir() {
                if (this.abierto) return;

                foco = document.activeElement;
                this.abierto = true;
                document.documentElement.classList.add('ebe-abierta');

                var self = this;
                var mio = ++turno;
                this.preparar();
                // El video tiene que estar a la vista al crear el lector: oculto, Safari lo pausa y la biblioteca lo esconde
                this.$nextTick(function () {
                    if (mio !== turno) return;
                    try { self.$refs.cerrar.focus({ preventScroll: true }); } catch (e) { /* sin foco */ }
                    self.encender(mio);
                });
            },

            cerrar() {
                if (!this.abierto) return;

                turno++;
                this.apagar();
                this.abierto = false;
                this.estado = 'cerrado';
                this.error = null;
                document.documentElement.classList.remove('ebe-abierta');

                // El foco vuelve al botón "Escanear", si sigue en la página
                var antes = foco;
                foco = null;
                try {
                    if (antes && document.contains(antes) && antes.focus) antes.focus({ preventScroll: true });
                } catch (e) { /* sin foco */ }
            },

            reintentar() {
                if (!this.abierto) return;

                var self = this;
                var mio = ++turno;
                this.apagar();
                this.preparar();
                this.$nextTick(function () {
                    if (mio === turno) self.encender(mio);
                });
            },

            // Todo como recién abierta
            preparar() {
                this.estado = 'cargando';
                this.error = null;
                this.aviso = APUNTA;
                this.ajeno = false;
                this.linterna = null;
                this.camaras = [];
                ultimo = { texto: null, t: 0 };
            },

            encender(mio) {
                if (window.isSecureContext === false) return this.mostrarError('inseguro');
                if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
                    return this.mostrarError('sin_soporte');
                }

                var self = this;

                cargar(cfg.biblioteca)
                    .then(function (QrScanner) {
                        if (mio !== turno) return; // se cerró mientras cargaba

                        // Un video nuevo cada vez: el anterior puede tener todavía una pausa de la biblioteca en camino
                        video = document.createElement('video');
                        video.className = 'ebe-video';
                        video.setAttribute('playsinline', '');
                        video.setAttribute('muted', '');
                        video.muted = true;
                        self.$refs.camara.appendChild(video);

                        var este = new QrScanner(video, function (resultado) {
                            self.leido(resultado && resultado.data, mio);
                        }, {
                            returnDetailedScanResult: true,
                            preferredCamera: 'environment',
                            maxScansPerSecond: LECTURAS_POR_SEGUNDO,
                            highlightScanRegion: true,
                            highlightCodeOutline: true,
                            // Cada cuadro sin QR es un "error" para la biblioteca: no hay nada que avisar
                            onDecodeError: function () {},
                        });
                        lector = este;

                        return este.start().then(function () {
                            if (mio !== turno) return; // se cerró mientras se abría la cámara
                            self.estado = 'mirando';
                            self.extras(este, QrScanner, mio);
                        });
                    })
                    .catch(function (err) {
                        if (mio !== turno) return;
                        self.diagnosticar(err, mio);
                    });
            },

            // La linterna y el botón de cambiar de cámara, si el equipo los tiene
            extras(este, QrScanner, mio) {
                var self = this;

                // El marco de la biblioteca late sin parar: quien pidió menos movimiento en su equipo lo ve quieto
                try {
                    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches && este.$overlay) {
                        este.$overlay.querySelectorAll('svg').forEach(function (svg) {
                            svg.getAnimations().forEach(function (a) { a.cancel(); });
                        });
                    }
                } catch (e) { /* sin animaciones que parar */ }

                este.hasFlash()
                    .then(function (si) { if (mio === turno) self.linterna = si ? false : null; })
                    .catch(function () {});

                QrScanner.listCameras(false)
                    .then(function (lista) { if (mio === turno) self.camaras = lista; })
                    .catch(function () {});
            },

            leido(texto, mio) {
                if (mio !== turno || this.estado !== 'mirando' || typeof texto !== 'string' || texto === '') return;

                var ahora = Date.now();
                if (texto === ultimo.texto && ahora - ultimo.t < REPETIDO_MS) return;
                ultimo = { texto: texto, t: ahora };

                var self = this;
                this.estado = 'buscando';
                this.ajeno = false;
                this.aviso = BUSCANDO;
                clearTimeout(relojAviso);

                // Si el servidor no contesta, la cámara no se queda esperando para siempre
                clearTimeout(relojEspera);
                relojEspera = setTimeout(function () {
                    if (mio === turno && self.estado === 'buscando') self.sinRespuesta();
                }, ESPERA_MS);

                this.$wire.escaneado(texto).then(function (r) {
                    clearTimeout(relojEspera);
                    if (mio !== turno) return;

                    // Una respuesta que no es la de escaneado() es un problema del pedido, no un QR ajeno
                    if (!r || typeof r.ok !== 'boolean') {
                        self.sinRespuesta();
                        return;
                    }

                    if (r.ok) {
                        // Es de Encarbox: la página ya muestra el paquete (o el aviso de que no se encontró)
                        vibrar();
                        self.cerrar();
                        return;
                    }

                    self.estado = 'mirando';
                    self.ajeno = true;
                    self.aviso = AJENO;
                    relojAviso = setTimeout(function () {
                        if (mio === turno && self.ajeno) {
                            self.ajeno = false;
                            self.aviso = APUNTA;
                        }
                    }, AVISO_MS);
                }, function () {
                    clearTimeout(relojEspera);
                    if (mio === turno) self.sinRespuesta();
                });
            },

            // Si el QR sigue a la vista se vuelve a mandar, pero no antes de REPETIDO_MS: así el aviso se alcanza a leer
            sinRespuesta() {
                ultimo.t = Date.now();
                this.estado = 'mirando';
                this.ajeno = true;
                this.aviso = SIN_RESPUESTA;
            },

            alternarLinterna() {
                if (!lector || this.linterna === null) return;

                var self = this;
                var este = lector;
                este.toggleFlash()
                    .then(function () { if (lector === este) self.linterna = este.isFlashOn(); })
                    .catch(function () { if (lector === este) self.linterna = null; });
            },

            // Pasa a la cámara que sigue (en el celular, la de adelante y la de atrás; en la computadora, las conectadas)
            cambiarCamara() {
                if (!lector || this.camaras.length < 2) return;

                var actual = null;
                try {
                    actual = video.srcObject.getVideoTracks()[0].getSettings().deviceId;
                } catch (e) { /* no se sabe cuál es: va la primera */ }

                var i = -1;
                this.camaras.forEach(function (c, j) { if (c.id === actual) i = j; });
                var siguiente = this.camaras[(i + 1) % this.camaras.length];

                var self = this;
                var este = lector;
                this.linterna = null;
                este.setCamera(siguiente.id)
                    .then(function () { return este.hasFlash(); })
                    .then(function (si) { if (lector === este) self.linterna = si ? false : null; })
                    .catch(function () {});
            },

            // La biblioteca dice "Camera not found." también cuando falta el permiso: se averigua cuál de las dos es
            diagnosticar(err, mio) {
                var self = this;
                var nombre = err && err.name ? err.name : '';

                if (err && err.ebTipo === 'sin_biblioteca') return this.mostrarError('sin_biblioteca');
                if (nombre === 'NotAllowedError' || nombre === 'SecurityError') return this.mostrarError('bloqueada');
                if (nombre === 'NotReadableError' || nombre === 'AbortError') return this.mostrarError('no_abre');

                this.apagar();
                permisoCamara()
                    .then(function (permiso) {
                        if (permiso === 'denied') return 'bloqueada';
                        return hayCamara().then(function (hay) { return hay ? 'no_abre' : 'sin_camara'; });
                    })
                    .then(function (tipo) {
                        if (mio === turno) self.mostrarError(tipo);
                    });
            },

            mostrarError(tipo) {
                this.apagar();
                this.estado = 'error';
                this.error = ERRORES[tipo] || ERRORES.no_abre;
            },

            // Suelta la cámara en el momento (la luz de la cámara se apaga) y saca el video de la ventana
            apagar() {
                clearTimeout(relojAviso);
                clearTimeout(relojEspera);

                if (lector) {
                    var este = lector;
                    lector = null;
                    // pause(true) corta la cámara ya; destroy() sola la cortaría recién en 300 ms
                    try {
                        var pausa = este.pause(true);
                        if (pausa && pausa.catch) pausa.catch(function () {});
                    } catch (e) { /* ya estaba parada */ }
                    try { este.destroy(); } catch (e) { /* ya estaba destruida */ }
                }

                video = null;
                var camara = this.$refs.camara;
                while (camara && camara.firstChild) camara.removeChild(camara.firstChild);
            },

            // Alpine la llama si la ventana sale de la página
            destroy() {
                turno++;
                this.apagar();
                document.documentElement.classList.remove('ebe-abierta');
            },
        };
    };
})();
